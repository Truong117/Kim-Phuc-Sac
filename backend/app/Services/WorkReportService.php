<?php

namespace App\Services;

use App\Enums\WorkStatus;
use App\Models\DailyReport;
use App\Models\DailyReportItem;
use App\Models\Department;
use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\ReportComment;
use App\Models\User;
use App\Services\Crm\CrmReportDraft;
use App\Services\Social\ReportFacebookPosts;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class WorkReportService
{
    public function __construct(
        private readonly ReportClock $clock,
        private readonly ReportCalendar $calendar,
        private readonly ReportScopeService $scope,
        private readonly AuthorizationService $authorization,
        private readonly KpsMembershipResolver $memberships,
        private readonly ReportParticipationService $participation,
        private readonly UserNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<DailyReport>
     */
    public function paginate(User $viewer, array $filters): LengthAwarePaginator
    {
        $query = $this->scope->queryFor($viewer)
            ->with(['user:id,name,email', 'department:id,name', 'location:id,name'])
            ->withCount([
                'items',
                'items as completed_items_count' => fn (Builder $query) => $query->where('status', WorkStatus::COMPLETED->value),
                'items as in_progress_items_count' => fn (Builder $query) => $query->where('status', WorkStatus::IN_PROGRESS->value),
                'items as blocked_items_count' => fn (Builder $query) => $query->where('status', WorkStatus::BLOCKED->value),
                'comments',
                'commentNotifications as unread_comment_count' => fn (Builder $query) => $query
                    ->where('recipient_user_id', $viewer->id)
                    ->whereNull('read_at'),
            ]);

        $this->applyFilters($query, $filters);

        return $query
            ->orderByDesc('report_date')
            ->orderByDesc('daily_reports.id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /** @return array<string, mixed> */
    public function today(User $user, bool $forDashboard = false): array
    {
        $membership = $this->activeMembership($user);
        $businessDate = $this->clock->businessDate();
        $holiday = $this->calendar->holidayForDate($businessDate, $membership->organization_id);
        $isWorkingDay = $this->clock->isWorkingDate($businessDate) && $holiday === null;
        $reportingRequired = $isWorkingDay && $this->participation->isParticipant($membership);
        $cutoff = $this->clock->cutoffForDate($businessDate);
        $report = DailyReport::query()
            ->where('organization_id', $membership->organization_id)
            ->where('user_id', $user->id)
            ->whereDate('report_date', $businessDate)
            ->first();

        if ($report !== null) {
            $this->loadDetail($report, $user, $forDashboard);
        }

        return [
            'business_date' => $businessDate,
            'cutoff_at' => $this->clock->inBusinessTimezone($cutoff)->toIso8601String(),
            'is_working_day' => $isWorkingDay,
            'holiday' => $holiday?->notice(),
            'is_window_closed' => ! $isWorkingDay || $this->clock->isWindowClosed(),
            'reporting_required' => $reportingRequired,
            'report' => $report,
            'can_create' => $reportingRequired
                && $this->authorization->allows($user, 'reports.create')
                && ! $this->clock->isWindowClosed()
                && $report === null,
        ];
    }

    public function makeupOptions(User $user): array
    {
        $membership = $this->activeMembership($user);
        $this->participation->ensureParticipant($membership);
        $today = $this->clock->businessDate();
        $end = $this->calendar->isReportingDate($today, $membership->organization_id) && $this->clock->isWindowClosed() ? $today : $this->clock->now()->subDay()->toDateString();
        $dates = $end < $this->clock->makeupPeriodStart() ? [] : $this->calendar->reportingDatesBetween($this->clock->makeupPeriodStart(), $end, $membership->organization_id);
        $existing = DailyReport::query()->where('organization_id', $membership->organization_id)
            ->where('user_id', $user->id)->whereBetween('report_date', [$this->clock->makeupPeriodStart(), $end])
            ->pluck('report_date')->map(fn ($date) => substr((string) $date, 0, 10))->all();

        return [
            'business_date' => $this->clock->businessDate(),
            'period_start' => $this->clock->makeupPeriodStart(), 'period_end' => $this->clock->now()->startOfWeek(1)->addDays(5)->toDateString(),
            'days' => collect(array_reverse($dates))->reject(fn ($date) => in_array($date, $existing, true))
                ->map(fn ($date) => ['date' => $date, 'can_submit' => $this->calendar->canMakeupDate($date),
                    'deadline_at' => $this->clock->inBusinessTimezone($this->clock->makeupDeadline($date)->subSecond())->toIso8601String()])->values()->all(),
        ];
    }

    public function makeupState(User $user, string $date): array
    {
        $membership = $this->activeMembership($user);
        $this->participation->ensureParticipant($membership);
        if ($date < $this->clock->makeupPeriodStart() || $date > $this->clock->businessDate() || ! $this->calendar->isReportingDate($date, $membership->organization_id)) {
            throw ValidationException::withMessages(['report_date' => 'Chọn ngày làm việc trong tuần hiện tại (Thứ Hai–Thứ Bảy).']);
        }
        $report = DailyReport::query()->where('organization_id', $membership->organization_id)
            ->where('user_id', $user->id)->whereDate('report_date', $date)->first();
        if ($report) {
            $this->loadDetail($report, $user);
        }

        return [
            'business_date' => $date, 'cutoff_at' => $this->clock->inBusinessTimezone($this->clock->makeupDeadline($date)->subSecond())->toIso8601String(),
            'is_working_day' => true, 'is_window_closed' => ! $this->calendar->canMakeupDate($date),
            'reporting_required' => true, 'report' => $report,
            'can_create' => $report === null && $this->calendar->canMakeupDate($date) && $this->authorization->allows($user, 'reports.create'),
        ];
    }

    public function createMakeup(User $author, string $date, array $items, array $details): DailyReport
    {
        return $this->createForDate($author, $items, $details, $date, true);
    }

    /**
     * @param  list<array{content: string, result?: string|null, status: string, note?: string|null}>  $items
     */
    public function create(User $author, array $items, array $details = []): DailyReport
    {
        return $this->createForDate($author, $items, $details, $this->clock->businessDate(), false);
    }

    private function createForDate(User $author, array $items, array $details, string $date, bool $isMakeup): DailyReport
    {
        $membership = $this->activeMembership($author);
        $this->participation->ensureParticipant($membership);
        $lockedAt = $this->clock->cutoffForDate($date);

        $this->ensureSubmissionWindow($date, $isMakeup, $membership->organization_id);

        try {
            $report = DB::transaction(function () use ($author, $membership, $date, $lockedAt, $items, $details, $isMakeup): DailyReport {
                Organization::query()->whereKey($membership->organization_id)->lockForUpdate()->firstOrFail();
                $this->ensureSubmissionWindow($date, $isMakeup, $membership->organization_id);

                $report = DailyReport::query()->create([
                    'organization_id' => $membership->organization_id,
                    'user_id' => $author->id,
                    'department_id' => $membership->department_id,
                    'location_id' => $membership->location_id,
                    'report_date' => $date,
                    'is_makeup' => $isMakeup,
                    'locked_at' => $lockedAt,
                    'next_day_plan' => $details['next_day_plan'] ?? null,
                ]);

                if (isset($details['crm_draft'])) {
                    app(CrmReportDraft::class)->apply($author, $report, $items, $details);
                    $report->next_day_plan = $details['next_day_plan'];
                    $report->save();
                }

                $this->replaceItems($report, $items, $author);

                return $report;
            });
        } catch (QueryException $exception) {
            $duplicateExists = DailyReport::query()
                ->where('organization_id', $membership->organization_id)
                ->where('user_id', $author->id)
                ->whereDate('report_date', $date)
                ->exists();

            if ($duplicateExists) {
                throw new ConflictHttpException('Báo cáo cho ngày này đã tồn tại.');
            }

            throw $exception;
        }

        return $this->loadDetail($report, $author);
    }

    private function ensureSubmissionWindow(string $date, bool $isMakeup, int $organizationId): void
    {
        if (! $this->calendar->isReportingDate($date, $organizationId)) {
            throw new ConflictHttpException('Ngày này thuộc lịch nghỉ, không thể tạo báo cáo công việc mới.');
        }

        if ($isMakeup) {
            // The target holiday was checked just above, including after taking the lock.
            if (! $this->clock->canMakeupDate($date)) {
                throw ValidationException::withMessages(['report_date' => 'Chỉ được nộp bù trong 3 ngày lịch tiếp theo và trong cùng tuần (Thứ Hai–Thứ Bảy).']);
            }
        } elseif ($this->clock->isLocked($this->clock->cutoffForDate($date))) {
            throw new ConflictHttpException('Đã hết thời gian tạo báo cáo hôm nay.');
        }
    }

    public function findVisible(User $viewer, int $reportId): DailyReport
    {
        $report = $this->scope->queryFor($viewer)->findOrFail($reportId);

        return $this->loadDetail($report, $viewer);
    }

    /**
     * @param  list<array{content: string, result?: string|null, status: string, note?: string|null}>  $items
     */
    public function update(User $author, int $reportId, array $items, array $details = []): DailyReport
    {
        $membership = $this->activeMembership($author);
        $this->participation->ensureParticipant($membership);

        $report = DB::transaction(function () use ($author, $membership, $reportId, $items, $details): DailyReport {
            Organization::query()->whereKey($membership->organization_id)->lockForUpdate()->firstOrFail();
            $report = DailyReport::query()
                ->where('organization_id', $membership->organization_id)
                ->where('user_id', $author->id)
                ->lockForUpdate()
                ->findOrFail($reportId);

            if (! $this->calendar->isReportingDate($report->report_date->toDateString(), $membership->organization_id)) {
                throw new ConflictHttpException('Báo cáo ngày nghỉ chỉ có thể xem và không thể chỉnh sửa.');
            }

            if ($this->clock->isLocked($report->locked_at)) {
                throw new ConflictHttpException('Báo cáo đã bị khóa và không thể chỉnh sửa.');
            }

            $existing = $report->items()->get()->keyBy('id');
            if ((int) ($details['form_version'] ?? 0) !== 3
                && $existing->contains(fn ($item) => filled($item->issue) || ! empty($item->evidence_links))) {
                throw new ConflictHttpException('Báo cáo có nội dung mới. Hãy tải lại trang trước khi chỉnh sửa.');
            }
            app(CrmReportDraft::class)->apply($author, $report, $items, $details);
            // Reapplying a removed preview keeps its persisted task link and first-completion anchor.
            foreach ($items as &$item) {
                if (! isset($item['id']) && ! empty($item['task_id'])) {
                    $linked = $existing->first(fn ($row) => (int) $row->task_id === (int) $item['task_id']);
                    if ($linked !== null) {
                        $item['id'] = $linked->id;
                    }
                }
            }
            unset($item);
            $itemIds = collect($items)->pluck('id')->filter();
            if ($itemIds->count() !== $itemIds->unique()->count()) {
                throw ValidationException::withMessages(['items' => 'Một đầu việc chỉ được cập nhật một lần trong báo cáo.']);
            }
            // Validate every identity before changing anything. IDs from another report are never accepted.
            foreach ($items as $item) {
                if (isset($item['id']) && ! $existing->has($item['id'])) {
                    throw ValidationException::withMessages(['items' => 'Đầu việc không thuộc báo cáo đang sửa.']);
                }
            }
            $tasks = app(ReportTaskProgress::class)->lock($author, $report, $items, $existing);
            // Resolve and lock new Page choices before taking any item write locks (same order as sync).
            $selections = [];
            foreach ($items as $index => $item) {
                $selections[$index] = app(ReportFacebookPosts::class)->selections($author, $item, isset($item['id']) ? $existing->get($item['id']) : null, $index);
            }
            // Move old positions outside the destination range before reordering a unique position index.
            $offset = (int) $existing->max('sort_order') + count($items) + 1;
            $report->items()->update(['sort_order' => DB::raw('sort_order + '.$offset)]);
            $existing = $report->items()->get()->keyBy('id');
            $kept = [];
            foreach ($items as $index => $item) {
                $values = [
                    'content' => $item['content'], 'result' => $item['result'] ?? '',
                    'status' => $item['status'], 'note' => $item['note'] ?? null, 'sort_order' => $index + 1,
                ];
                foreach (['issue', 'evidence_links'] as $field) {
                    if (array_key_exists($field, $item)) {
                        $values[$field] = $item[$field];
                    }
                }
                $row = isset($item['id']) ? $existing->get($item['id']) : $report->items()->make();
                $values['facebook_selections'] = $selections[$index];
                if ($row->exists && ($row->evidence_links !== ($values['evidence_links'] ?? $row->evidence_links) || ($row->facebook_selections ?? []) !== $values['facebook_selections'])) {
                    DB::table('social_post_sources')->where('daily_report_item_id', $row->id)->delete();
                }
                $row->fill($values)->save();
                app(ReportTaskProgress::class)->apply($author, $report, $row, $item, $tasks);
                $kept[] = $row->id;
            }
            $report->items()->whereNotIn('id', $kept)->delete();
            if (array_key_exists('next_day_plan', $details)) {
                $report->next_day_plan = $details['next_day_plan'];
            }
            $report->touch();

            return $report;
        });

        return $this->loadDetail($report, $author);
    }

    public function addComment(User $author, int $reportId, string $content): ReportComment
    {
        $membership = $this->activeMembership($author);

        return DB::transaction(function () use ($author, $membership, $reportId, $content): ReportComment {
            $query = $this->scope->queryFor($author, 'reports.view');
            $query = $this->scope->apply($query, $author, $membership, 'reports.comment');
            $report = $query->lockForUpdate()->findOrFail($reportId);

            if ($report->user_id === $author->id) {
                throw new AccessDeniedHttpException('Không thể bình luận báo cáo của chính mình.');
            }

            if (! $this->clock->isLocked($report->locked_at)) {
                throw new ConflictHttpException('Chỉ có thể bình luận sau thời hạn báo cáo.');
            }

            $comment = $report->comments()->create([
                'author_user_id' => $author->id,
                'content' => $content,
            ]);

            $this->notifications->createReportCommentNotification($report, $comment, $author);

            return $comment->load('author:id,name');
        });
    }

    /** @return array<string, array{visible: bool, options: array<int, array{id: int, name: string}>}> */
    public function references(User $viewer): array
    {
        $visibleReports = $this->scope->queryFor($viewer);

        $employees = User::query()
            ->whereIn('id', (clone $visibleReports)->select('daily_reports.user_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
            ->all();
        $departments = Department::query()
            ->whereIn('id', (clone $visibleReports)->whereNotNull('daily_reports.department_id')->select('daily_reports.department_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])
            ->all();
        $locations = Location::query()
            ->whereIn('id', (clone $visibleReports)->whereNotNull('daily_reports.location_id')->select('daily_reports.location_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Location $location): array => ['id' => $location->id, 'name' => $location->name])
            ->all();

        return [
            'employees' => ['visible' => count($employees) > 1, 'options' => $employees],
            'departments' => ['visible' => count($departments) > 1, 'options' => $departments],
            'locations' => ['visible' => count($locations) > 1, 'options' => $locations],
        ];
    }

    private function activeMembership(User $user): OrganizationMembership
    {
        return $this->memberships->activeMembershipFor($user) ?? throw new AccessDeniedHttpException;
    }

    /**
     * @param  Builder<DailyReport>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when($filters['from_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('report_date', '>=', $date))
            ->when($filters['to_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('report_date', '<=', $date))
            ->when($filters['user_id'] ?? null, fn (Builder $query, int $id) => $query->where('daily_reports.user_id', $id))
            ->when($filters['department_id'] ?? null, fn (Builder $query, int $id) => $query->where('daily_reports.department_id', $id))
            ->when($filters['location_id'] ?? null, fn (Builder $query, int $id) => $query->where('daily_reports.location_id', $id))
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query
                        ->whereHas('user', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('items', fn (Builder $query) => $query
                            ->where('content', 'like', "%{$search}%")
                            ->orWhere('result', 'like', "%{$search}%")
                            ->orWhere('note', 'like', "%{$search}%"));
                });
            })
            ->when($filters['status'] ?? null, function (Builder $query, string $status): void {
                match (WorkStatus::from($status)) {
                    WorkStatus::BLOCKED => $query->whereHas('items', fn (Builder $query) => $query->where('status', WorkStatus::BLOCKED->value)),
                    WorkStatus::IN_PROGRESS => $query
                        ->whereDoesntHave('items', fn (Builder $query) => $query->where('status', WorkStatus::BLOCKED->value))
                        ->where(fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->where('status', WorkStatus::IN_PROGRESS->value))->orWhereDoesntHave('items')),
                    WorkStatus::COMPLETED => $query->whereHas('items')->whereDoesntHave('items', fn (Builder $query) => $query->where('status', '!=', WorkStatus::COMPLETED->value)),
                };
            });
    }

    /**
     * @param  list<array{content: string, result?: string|null, status: string, note?: string|null}>  $items
     */
    private function replaceItems(DailyReport $report, array $items, User $author): void
    {
        $progress = app(ReportTaskProgress::class);
        $tasks = $progress->lock($author, $report, $items);
        $facebook = app(ReportFacebookPosts::class);
        $batch = [];
        foreach ($items as $index => $item) {
            $row = $report->items()->make([
                'content' => $item['content'],
                'result' => $item['result'] ?? '',
                'status' => $item['status'],
                'note' => $item['note'] ?? null,
                'issue' => $item['issue'] ?? null,
                'evidence_links' => $item['evidence_links'] ?? null,
                'facebook_selections' => $facebook->selections($author, $item, null, $index),
                'sort_order' => $index + 1,
            ]);
            // Linked progress needs generated item IDs immediately, including on mixed reports.
            if ($tasks !== [] || count($items) === 1) {
                $row->save();
                $progress->apply($author, $report, $row, $item, $tasks);
            } else {
                // Keep relationship keys, timestamps, enum and JSON casts on the model.
                $batch[] = $row->updateTimestamps()->getAttributes();
            }
        }
        foreach (array_chunk($batch, 10) as $rows) {
            DailyReportItem::query()->insert($rows);
        }
    }

    private function loadDetail(DailyReport $report, User $viewer, bool $forDashboard = false): DailyReport
    {
        $report->load($forDashboard ? ['items'] : [
            'user:id,name,email',
            'department:id,name',
            'location:id,name',
            'items',
            'comments.author:id,name',
        ])->loadCount([
            'commentNotifications as unread_comment_count' => fn (Builder $query) => $query
                ->where('recipient_user_id', $viewer->id)
                ->whereNull('read_at'),
        ]);

        $report->setAttribute('can_edit', $report->user_id === $viewer->id
            && $this->participation->isParticipant($viewer)
            && $this->authorization->allows($viewer, 'reports.create')
            && $this->calendar->isReportingDate($report->report_date->toDateString(), $report->organization_id)
            && ! $this->clock->isLocked($report->locked_at));
        $report->setAttribute('can_comment', $this->canComment($viewer, $report));

        return $report;
    }

    private function canComment(User $viewer, DailyReport $report): bool
    {
        if ($report->user_id === $viewer->id
            || ! $this->clock->isLocked($report->locked_at)
            || ! $this->authorization->allows($viewer, 'reports.comment')) {
            return false;
        }

        return $this->scope->queryFor($viewer, 'reports.comment')->whereKey($report->id)->exists();
    }
}
