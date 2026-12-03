<?php

namespace App\Services\AI;

use App\Jobs\GenerateWorkReportAnalysis;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Models\WorkReportAnalysisUnit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class WorkReportAnalysisService
{
    public function __construct(private readonly WorkReportSnapshot $sources) {}

    public function settings(): array
    {
        $settings = config('work_report_ai');
        unset($settings['gateway']['api_key'], $settings['enabled'], $settings['queue_connection']);
        $settings['unit_attempts'] = min(3, max(1, (int) $settings['unit_attempts']));
        foreach (['employee_output_tokens', 'summary_output_tokens'] as $key) {
            $settings[$key] = min(32000, max(1, (int) $settings[$key]));
        }
        $settings['grouped_work_version'] = WorkReportGroupedWork::VERSION;
        $settings['prompt_version'] = WorkReportAnalysisOutput::VERSION;
        $settings['schema_version'] = WorkReportAnalysisOutput::SCHEMA_VERSION;
        $settings['weekly_summary_version'] = WorkReportAnalysisOutput::WEEKLY_SUMMARY_VERSION;
        $settings['instructions_hash'] = hash('sha256', WorkReportAnalysisOutput::instructions());
        $settings['schema_hash'] = WorkReportSnapshot::hash(WorkReportAnalysisOutput::schema());

        return $settings;
    }

    public function preview(User $viewer, string $end, int $days, ?int $department): array
    {
        $capture = $this->sources->capture($viewer, $end, $days, $department);
        $snapshot = $capture['snapshot'];
        $scopeHash = WorkReportSnapshot::hash($snapshot['scope']);
        $query = WorkReportAnalysis::query()->where('organization_id', $snapshot['scope']['organization_id'])
            ->where('scope_hash', $scopeHash)->where('end_date', $end)->where('days', $days)
            ->where('department_id', $department);
        $latest = (clone $query)->latest('id')->first();
        $run = (clone $query)->whereIn('status', ['completed', 'partial'])->latest('id')->first() ?? $latest;
        $inventories = $this->employeeInventories($snapshot);
        $sales = ReportedSalesTotals::calculate($snapshot['reports'], $snapshot['period']);

        return [
            'enabled' => (bool) config('work_report_ai.enabled'),
            'mode' => config('work_report_ai.driver'), 'period' => $snapshot['period'],
            'departments' => $this->sources->departments($viewer),
            'max_days_back' => (int) config('work_report_ai.max_days_back'),
            'work_counts' => $snapshot['work_counts'],
            'sales_metrics' => $sales['total'],
            'employees' => array_map(fn ($e) => [...$e, 'work_inventory' => $inventories[$e['employee_id']] ?? [],
                'sales_metrics' => $sales['employees'][$e['employee_id']] ?? ReportedSalesTotals::calculate([], $snapshot['period'])['total']], $snapshot['employees']),
            'daily_coverage' => $snapshot['daily_coverage'] ?? null,
            'source_reports' => $this->sourcePayloads($snapshot),
            'run' => $run === null ? null : $this->payload($viewer, $this->show($viewer, (int) $run->id), $capture['source_hash']),
            'latest_attempt' => $latest !== null && $latest->id !== $run?->id
                ? ['id' => $this->show($viewer, (int) $latest->id)->id, 'status' => $latest->status] : null,
        ];
    }

    public function request(User $viewer, string $end, int $days, ?int $department): WorkReportAnalysis
    {
        $this->sources->membership($viewer);
        $this->ensureEnabled();
        $capture = $this->sources->capture($viewer, $end, $days, $department);
        $snapshot = $capture['snapshot'];
        if ($snapshot['reports'] === []) {
            throw ValidationException::withMessages(['end_date' => 'Không có báo cáo đã khóa trong kỳ và phạm vi đã chọn. Bản nháp không được đưa vào AI.']);
        }
        $settings = $this->settings();
        $inputs = $this->inputsFor($snapshot, $settings);
        $key = WorkReportSnapshot::hash([$snapshot['scope'], $snapshot['period'], $department, $capture['source_hash'], WorkReportBudgetPolicy::contentSettings($settings)]);
        $run = DB::transaction(function () use ($viewer, $snapshot, $capture, $settings, $inputs, $key, $department, $end, $days): WorkReportAnalysis {
            // Retain pre-fix canonical cache entries when only the operational monthly cap changed.
            // Explicit revisions have their own identity and must never replace the canonical run.
            $legacy = WorkReportAnalysis::query()->where('organization_id', $snapshot['scope']['organization_id'])
                ->where('scope_hash', WorkReportSnapshot::hash($snapshot['scope']))
                ->where('source_hash', $capture['source_hash'])->where('end_date', $end)->where('days', $days)
                ->where('department_id', $department)->whereDoesntHave('revisionRecord')->latest('id')->get()
                ->first(fn ($candidate) => WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($candidate->analysis_config))
                    === WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($settings)));
            if ($legacy !== null) {
                return $legacy;
            }
            $run = WorkReportAnalysis::query()->createOrFirst(['cache_key' => $key], [
                'organization_id' => $snapshot['scope']['organization_id'], 'requested_by_user_id' => $viewer->id,
                'scope_hash' => WorkReportSnapshot::hash($snapshot['scope']), 'source_hash' => $capture['source_hash'],
                'start_date' => $snapshot['period']['start_date'], 'end_date' => $end, 'days' => $days,
                'department_id' => $department, 'snapshot' => $snapshot, 'analysis_config' => $settings,
                'captured_at' => $capture['captured_at'], 'status' => 'pending',
            ]);
            if ($run->wasRecentlyCreated) {
                $this->initializeUnits($run, $inputs, $this->reusableInputs($viewer, $run, $inputs));
            }

            return $run;
        });

        return $run->refresh();
    }

    public function initializeUnits(WorkReportAnalysis $run, array $inputs, array $reused = []): void
    {
        foreach ($inputs as $index => $input) {
            $source = $reused[$index] ?? null;
            $run->units()->create(['unit_key' => 'employee:'.$input['employee_id'].':'.$index,
                'input' => $source === null ? $input : [...$input, '_reused_from_unit_id' => $source->id],
                ...($source === null ? [] : ['status' => 'completed', 'result' => $source->result,
                    'ai_usage_record_id' => $source->ai_usage_record_id,
                    'input_tokens' => 0, 'output_tokens' => 0, 'cost_microusd' => 0])]);
        }
        $run->units()->create(['unit_key' => 'summary', 'status' => 'waiting', 'input' => []]);
        DB::afterCommit(function () use ($run, $reused): void {
            $this->dispatchPending($run);
            if ($reused !== []) {
                app(WorkReportAnalysisWorker::class)->settle((int) $run->id);
            }
        });
    }

    /** Reuse exact, validated inputs under the same contract; generation caps may differ. */
    private function reusableInputs(User $viewer, WorkReportAnalysis $run, array $inputs): array
    {
        $previous = WorkReportAnalysis::query()->where('organization_id', $run->organization_id)
            ->where('scope_hash', $run->scope_hash)->where('end_date', $run->end_date->toDateString())
            ->where('days', $run->days)->where('department_id', $run->department_id)
            ->where('id', '<', $run->id)->whereIn('status', ['completed', 'partial'])->latest('id')->first();
        if ($previous === null || $this->reuseContractHash($previous->analysis_config) !== $this->reuseContractHash($run->analysis_config)) {
            return [];
        }
        try {
            $previous = $this->show($viewer, (int) $previous->id);
        } catch (NotFoundHttpException|ModelNotFoundException) {
            return [];
        }
        $candidates = [];
        foreach ($previous->units()->where('unit_key', 'like', 'employee:%')->where('status', 'completed')->get() as $unit) {
            $input = $unit->input;
            unset($input['_reused_from_unit_id']);
            // Feedback belongs to the frozen input and must also match; never silently reuse a different review.
            try {
                WorkReportAnalysisOutput::validate($unit->result, $input['reports'], true, conciseWeekly: WorkReportAnalysisOutput::conciseDecisions($previous->analysis_config, (int) $previous->days));
                WorkReportGroupedWork::validate($unit->result['work_groups'] ?? null, $input['reports']);
                $candidates[WorkReportSnapshot::hash($input)] = $unit;
            } catch (\RuntimeException) {
                continue;
            }
        }
        $reused = [];
        foreach ($inputs as $index => $input) {
            $candidate = $candidates[WorkReportSnapshot::hash($input)] ?? null;
            if ($candidate !== null) {
                $reused[$index] = $candidate;
            }
        }

        return $reused;
    }

    private function reuseContractHash(array $settings): string
    {
        // Output caps affect generation capacity, not already validated content.
        // Monthly policy does not alter content. Model, prices, source and privacy still match.
        $settings = WorkReportBudgetPolicy::contentSettings($settings);
        unset($settings['employee_output_tokens'], $settings['summary_output_tokens']);

        return WorkReportSnapshot::hash($settings);
    }

    private function retryableUnit(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit): bool
    {
        if ($unit->status !== 'failed' || $unit->attempts >= $run->analysis_config['unit_attempts']
            || in_array($unit->error_code, ['AI_OUTPUT_TRUNCATED', 'AI_NO_VALID_PARTS'], true)
            || ($unit->unit_key === 'summary' && isset($unit->input['_batch_ids']) && ! ($unit->input['_consolidate'] ?? false))) {
            return false;
        }
        // Legacy incomplete rows did not distinguish truncation. A higher current
        // cap needs a new run; retry must never silently change the saved limit.
        $summary = str_starts_with($unit->unit_key, 'summary');

        return $unit->error_code !== 'AI_INCOMPLETE'
            || WorkReportExecutionPolicy::outputTokens($this->settings(), $summary)
                <= WorkReportExecutionPolicy::outputTokens($run->analysis_config, $summary);
    }

    public function activeUnits(WorkReportAnalysis $run, ?Collection $units = null): Collection
    {
        $units ??= $run->units;
        $ids = $units->firstWhere('unit_key', 'summary')?->input['_batch_ids'] ?? [];

        return $units->filter(fn ($u) => ! str_starts_with($u->unit_key, 'summary:batch:') || in_array($u->id, $ids, true));
    }

    public function canReuseEmployees(WorkReportAnalysis $run): bool
    {
        $settings = $this->settings();
        $units = $run->units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'));

        return in_array($run->status, ['completed', 'partial'], true)
            && WorkReportAnalysisOutput::canExecute($run->analysis_config)
            && ($run->analysis_config['prompt_version'] ?? null) === $settings['prompt_version']
            && ($run->analysis_config['instructions_hash'] ?? null) === $settings['instructions_hash']
            && $run->analysis_config['driver'] === $settings['driver']
            && ($settings['driver'] === 'fake' || $run->analysis_config['gateway']['model'] === $settings['gateway']['model'])
            && $units->isNotEmpty() && $units->every(fn ($u) => $u->status === 'completed');
    }

    public function inputsFor(array $snapshot, array $settings, ?string $feedback = null): array
    {
        if (count($snapshot['reports']) > (int) $settings['max_reports']
            || strlen(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > (int) $settings['max_snapshot_bytes']) {
            $this->limitError();
        }
        if ($settings['use_daily_documents'] ?? false) {
            return $this->withSocialMetrics(WorkReportDailyDocuments::inputs($snapshot, $settings, $feedback), $snapshot, $settings);
        }
        $contexts = WorkReportSalesContext::employees($snapshot, $settings);
        $groups = [];
        // Size the exact inventory the reviewer will receive, including its metadata.
        $limit = min(24000, max(2000, (int) $settings['unit_input_bytes']));
        $bytes = fn (array $reports, int $id): int => strlen(json_encode([
            'employee_id' => $id, 'period' => $snapshot['period'], 'work_inventory' => WorkReportWeeklyWork::build($reports),
            'review_feedback' => $feedback, 'analysis_stage' => 'employee_review',
            ...((int) $snapshot['period']['days'] === 7 || WorkReportAnalysisOutput::isFocused($settings) ? ['source_scope' => 'complete'] : []),
            ...($contexts[$id] ?? []),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        foreach ($snapshot['reports'] as $report) {
            foreach ($report['items'] as $item) {
                $id = $report['employee_id'];
                $entry = ['report_id' => $report['report_id'], 'date' => $report['date'], 'items' => [$item]];
                $last = count($groups[$id] ?? []) - 1;
                if ($last < 0 || $bytes([...$groups[$id][$last], $entry], (int) $id) > $limit) {
                    $groups[$id][] = [];
                    $last++;
                }
                if ($bytes([$entry], (int) $id) > $limit) {
                    $this->limitError();
                }
                $groups[$id][$last][] = $entry;
            }
        }
        $inputs = [];
        foreach ($groups as $id => $chunks) {
            foreach ($chunks as $reports) {
                $inputs[] = ['employee_id' => (int) $id, 'period' => $snapshot['period'], 'reports' => $reports, 'review_feedback' => $feedback, ...($contexts[$id] ?? [])];
            }
        }
        if ($inputs === [] || count($inputs) + 1 > min(200, max(2, (int) $settings['max_units']))) {
            $this->limitError();
        }

        return $this->withSocialMetrics($inputs, $snapshot, $settings);
    }

    private function withSocialMetrics(array $inputs, array $snapshot, array $settings): array
    {
        if (empty($snapshot['social_metrics'])) {
            return $inputs;
        }
        foreach ($inputs as &$input) {
            $itemIds = array_merge([], ...array_map(fn ($report) => array_column($report['items'], 'item_id'), $input['reports']));
            $metrics = [];
            foreach ($snapshot['social_metrics'] ?? [] as $row) {
                $ids = array_values(array_intersect($row['item_ids'], $itemIds));
                if ($ids !== []) {
                    $metrics[] = [...$row, 'item_ids' => $ids, 'report_ids' => array_values(array_intersect($row['report_ids'], array_column($input['reports'], 'report_id')))];
                }
            }
            if ($metrics !== []) {
                $input['social_metrics'] = $metrics;
                $input['social_metrics_policy'] = 'Numbers are database-derived observations. Delta is net change only between observed_from and observed_to, not a full-period event count. Null means unavailable. Negative delta can be a provider correction. Deduplicate post_id across reports; do not assign exclusive employee credit or infer organic/paid causes.';
            }
            if (strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > (int) $settings['unit_input_bytes']) {
                $this->limitError();
            }
        }

        return $inputs;
    }

    private function limitError(): never
    {
        throw ValidationException::withMessages(['scope' => 'Vượt giới hạn xử lý. Hãy giảm kỳ hoặc chọn phòng ban. Chưa có lượt AI nào được tạo.']);
    }

    public function show(User $viewer, int $id): WorkReportAnalysis
    {
        $scope = $this->sources->scope($viewer);
        $run = WorkReportAnalysis::query()->where('organization_id', $scope['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($scope))->findOrFail($id);
        $ids = array_column($run->snapshot['reports'], 'report_id');
        if ($this->sources->scopedReports($viewer)->whereIn('daily_reports.id', $ids)->count() !== count($ids)) {
            throw new NotFoundHttpException;
        }

        return $run;
    }

    public function history(User $viewer): array
    {
        $scope = $this->sources->scope($viewer);

        return WorkReportAnalysis::query()->where('organization_id', $scope['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($scope))->latest('id')->limit(100)->get()
            ->filter(function ($run) use ($viewer) {
                try {
                    $this->show($viewer, (int) $run->id);

                    return true;
                } catch (NotFoundHttpException|ModelNotFoundException) {
                    return false;
                }
            })->map(fn ($run) => $this->payload($viewer, $run, includeContent: false))->values()->all();
    }

    public function payload(User $viewer, WorkReportAnalysis $run, ?string $currentHash = null, bool $includeContent = true): array
    {
        $snapshot = $run->snapshot;
        if ($currentHash === null) {
            // Historical ranges remain readable after the creation window has expired.
            try {
                $currentHash = $this->sources->capture($viewer, $run->end_date->toDateString(), (int) $run->days, $run->department_id)['source_hash'];
            } catch (ValidationException) {
                $currentHash = null;
            }
        }
        $sales = $includeContent ? ReportedSalesTotals::calculate($snapshot['reports'], $snapshot['period']) : null;
        $allUnits = $run->units;
        $inventories = $includeContent ? $this->employeeInventories($snapshot) : [];
        $units = $this->activeUnits($run, $allUnits);
        $terminal = $units->whereIn('status', ['completed', 'failed']);
        $employees = [];
        foreach ($snapshot['employees'] as $employee) {
            $parts = $units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'.$employee['employee_id'].':'));
            $done = $parts->where('status', 'completed');
            $failed = $parts->where('status', 'failed');
            $result = array_fill_keys(WorkReportAnalysisOutput::SECTIONS, []);
            $quantities = [];
            foreach ($done as $part) {
                array_push($quantities, ...($part->result['quantity_observations'] ?? []));
                foreach (WorkReportAnalysisOutput::SECTIONS as $field) {
                    $result[$field] = array_merge($result[$field], $part->result[$field]);
                }
            }
            $employees[] = [...$employee,
                ...($includeContent ? ['sales_metrics' => $sales['employees'][$employee['employee_id']] ?? ReportedSalesTotals::calculate([], $snapshot['period'])['total']] : []),
                'work_inventory' => $inventories[$employee['employee_id']] ?? [],
                'work_groups' => array_merge(...$done->map(fn ($u) => $u->result['work_groups'] ?? [])->values()->all()),
                'work_totals' => WorkReportWorkTotals::totals($quantities),
                'status' => $parts->isEmpty() ? 'no_data' : ($done->count() === $parts->count() ? 'completed' : ($terminal->count() === $units->count() ? ($done->isNotEmpty() ? 'partial' : 'failed') : 'running')),
                'completed_units' => $done->count(), 'total_units' => $parts->count(), 'failed_units' => $failed->count(),
                'source_report_ids' => array_column(array_values(array_filter($snapshot['reports'], fn ($r) => $r['employee_id'] === $employee['employee_id'])), 'report_id'),
                'result' => $includeContent && $done->isNotEmpty() ? $result : null,
            ];
        }

        $weekly = $includeContent && (int) $run->days === 7;
        $result = $includeContent ? $run->result : null;
        $weeklyFields = [];
        if ($weekly) {
            $employees = array_map(fn ($e) => WeeklyRevenuePresentation::employee($e, $snapshot['period']['end_date']), $employees);
            if (($run->analysis_config['weekly_summary_version'] ?? null) === WorkReportAnalysisOutput::WEEKLY_SUMMARY_VERSION) {
                $employees = array_map(fn ($e) => [...$e, 'weekly_figures' => WeeklyReportFigures::build(
                    $e['work_totals'], $e['weekly_revenue'] ?? null,
                )], $employees);
            }
        }
        if ($includeContent) {
            $weeklyFields['can_export_word'] = $this->sources->membership($viewer)->roles()
                ->whereIn('roles.code', ['ADMIN', 'EXECUTIVE_ASSISTANT'])->exists();
        }
        $revision = $run->revisionRecord;

        return [
            'id' => $run->id, 'status' => $run->status, 'period' => $snapshot['period'],
            'department_id' => $run->department_id, 'scope' => $snapshot['scope'], 'source_hash' => $run->source_hash,
            'source_changed' => $currentHash === null ? null : $run->source_hash !== $currentHash,
            'config_changed' => WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($run->analysis_config))
                !== WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($this->settings())),
            'requires_new_run' => ! WorkReportAnalysisOutput::canExecute($run->analysis_config),
            'captured_at' => $run->captured_at->toIso8601String(), 'completed_at' => $run->completed_at?->toIso8601String(),
            'requested_by_user_id' => $run->requested_by_user_id,
            'requested_by_name' => $run->requester?->name,
            'created_at' => $run->created_at->toIso8601String(),
            'revision' => ['number' => $revision?->revision_number ?? 1, 'root_id' => $revision?->root_analysis_id ?? $run->id,
                'parent_id' => $revision?->parent_analysis_id],
            'can_regenerate' => (bool) config('work_report_ai.enabled') && in_array($run->status, ['completed', 'partial'], true),
            'can_regenerate_summary' => (bool) config('work_report_ai.enabled') && $this->canReuseEmployees($run),
            'summary_parts' => count($units->firstWhere('unit_key', 'summary')?->input['_batch_ids'] ?? []),
            'reused_employee_units' => $units->filter(fn ($u) => isset($u->input['_reused_from_unit_id']))->count(),
            'provider' => $run->analysis_config['driver'], 'is_mock' => $run->analysis_config['driver'] === 'fake',
            'model' => $run->analysis_config['driver'] === 'fake' ? 'deterministic-v2' : $run->analysis_config['gateway']['model'],
            'prompt_version' => $run->analysis_config['prompt_version'], 'schema_version' => $run->analysis_config['schema_version'],
            'work_counts' => $snapshot['work_counts'], 'progress' => ['finished' => $terminal->count(), 'total' => $units->count()],
            'result' => $result, 'employees' => $includeContent ? $employees : [], ...$weeklyFields,
            ...($includeContent ? ['sales_metrics' => $sales['total']] : []),
            'daily_coverage' => $snapshot['daily_coverage'] ?? null,
            'source_reports' => $includeContent ? $this->sourcePayloads($snapshot) : [],
            'errors' => $units->where('status', 'failed')->map(fn ($u) => ['unit_key' => $u->unit_key, 'code' => $u->error_code,
                'max_output_tokens' => WorkReportExecutionPolicy::outputTokens($run->analysis_config, str_starts_with($u->unit_key, 'summary')),
            ])->values()->all(),
            'can_retry' => (bool) config('work_report_ai.enabled') && WorkReportAnalysisOutput::canExecute($run->analysis_config)
                && $units->contains(fn ($u) => $this->retryableUnit($run, $u)),
            'usage' => [
                'input_tokens' => $allUnits->contains(fn ($u) => $u->status !== 'completed' || $u->input_tokens === null) ? null : $allUnits->sum('input_tokens'),
                'output_tokens' => $allUnits->contains(fn ($u) => $u->status !== 'completed' || $u->output_tokens === null) ? null : $allUnits->sum('output_tokens'),
                'cost_microusd' => $allUnits->contains(fn ($u) => $u->cost_microusd === null) ? null : $allUnits->sum('cost_microusd'),
            ],
        ];
    }

    private function sourcePayloads(array $snapshot): array
    {
        $people = array_column($snapshot['employees'], null, 'employee_id');

        return array_map(fn ($r) => [
            'id' => $r['report_id'], 'employee_id' => $r['employee_id'], 'employee_name' => $people[$r['employee_id']]['name'],
            'department_name' => $r['department_name'], 'date' => $r['date'],
            'item_ids' => array_column($r['items'], 'item_id'),
        ], $snapshot['reports']);
    }

    private function employeeInventories(array $snapshot): array
    {
        $reports = [];
        foreach ($snapshot['reports'] as $report) {
            $reports[$report['employee_id']][] = $report;
        }

        return array_map(fn ($items) => WorkReportWeeklyWork::build($items), $reports);
    }

    public function retry(User $viewer, int $id): WorkReportAnalysis
    {
        $run = $this->show($viewer, $id);
        $this->ensureEnabled();
        DB::transaction(function () use ($run): void {
            $run = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($run->id);
            if (! WorkReportAnalysisOutput::canExecute($run->analysis_config)) {
                throw ValidationException::withMessages(['analysis' => 'Không thể tiếp tục hoặc thử lại theo đúng quy chuẩn đã lưu. Kết quả cũ vẫn đọc được; hãy tạo một lượt phân tích mới.']);
            }
            $active = $this->activeUnits($run, $run->units()->get());
            $retryable = $active->filter(fn ($u) => $this->retryableUnit($run, $u));
            if (in_array($run->status, ['pending', 'running'], true) || $retryable->isEmpty()) {
                return;
            }
            $employees = $retryable->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'));
            if ($employees->isNotEmpty()) {
                // Employee results will change the summary plan. Never pay to retry an obsolete batch.
                $retryable = $employees;
            }
            $run->units()->whereIn('id', $retryable->pluck('id'))->where('status', 'failed')
                ->update(['status' => 'pending', 'error_code' => null, 'lease_token' => null, 'leased_until' => null]);
            // An earlier summary must be regenerated when missing employee parts are retried.
            if ($run->units()->where('status', 'pending')->where('unit_key', '!=', 'summary')->exists()) {
                $summary = $run->units()->where('unit_key', 'summary')->firstOrFail();
                $summary->update(['status' => 'waiting', 'result' => null,
                    'input' => $employees->isNotEmpty() ? [] : $summary->input]);
            }
            $run->update(['status' => 'pending', 'result' => null, 'completed_at' => null]);
            DB::afterCommit(fn () => $this->dispatchPending($run));
        });

        return $run->refresh();
    }

    public function dispatchPending(WorkReportAnalysis $run): void
    {
        foreach ($this->activeUnits($run, $run->units()->get())->where('status', 'pending') as $unit) {
            GenerateWorkReportAnalysis::dispatch((int) $unit->id)
                ->onConnection(config('work_report_ai.queue_connection') ?? (config('queue.default') === 'sync' ? 'sync' : 'work_report_ai'))
                ->onQueue('ai-work-reports');
        }
    }

    private function ensureEnabled(): void
    {
        if (! config('work_report_ai.enabled')) {
            throw ValidationException::withMessages(['feature' => 'Phân tích báo cáo bằng AI đang tắt. Vẫn có thể đọc kết quả đã lưu.']);
        }
    }
}
