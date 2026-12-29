<?php

namespace App\Services\Assistant;

use App\Enums\TaskStatus;
use App\Models\User;
use App\Services\Crm\CrmAccess;
use App\Services\DashboardService;
use App\Services\KpsMembershipResolver;
use App\Services\ReportClock;
use App\Services\TaskScopeService;
use Carbon\CarbonImmutable;

/** The only outward-facing data here is facts. Selection, version and substitutions stay in KPS. */
final class AssistantDraftSource
{
    public function read(User $user, array $menu, array $selection): array
    {
        $now = app(ReportClock::class)->now();

        return match ($selection['type']) {
            'meeting' => $this->meeting($user, $menu, $selection, $now),
            'tasks' => $this->tasks($user, $menu, $selection, $now),
            'reminder' => $this->reminder($user, $menu, $selection, $now),
        };
    }

    private function meeting(User $user, array $menu, array $selection, CarbonImmutable $now): array
    {
        abort_unless($menu['organization'] && in_array('progress', $menu['topics'], true), 403);
        $dashboard = app(DashboardService::class)->overview($user);
        abort_unless($dashboard['mode'] === 'organization', 403);
        $cutoff = CarbonImmutable::parse($dashboard['cutoff_at']);
        $counts = $dashboard['reporting'];
        $expected = $counts['expected'];
        $submitted = $counts['submitted'];
        $missing = $counts['missing'];
        // Even an organization aggregate can identify an individual with a single reporter.
        abort_unless($dashboard['is_working_day'] && $dashboard['business_date'] === $now->toDateString()
            && $now->lt($cutoff) && $expected > 1 && $submitted >= 0 && $missing >= 0
            && $submitted + $missing === $expected, 422);

        $facts = ["Toàn công ty · Đã lưu $submitted/$expected", "Chưa lưu $missing"];
        $slots = ['{saved}' => "$submitted/$expected", '{missing}' => (string) $missing];
        if ($selection['cutoff'] ?? true) {
            $slots['{cutoff}'] = $cutoff->format('H:i');
            $facts[] = 'Giờ khóa '.$slots['{cutoff}'];
        }

        return ['facts' => $facts, 'slots' => $slots, 'version' => [$dashboard['business_date'], $dashboard['cutoff_at']]];
    }

    private function tasks(User $user, array $menu, array $selection, CarbonImmutable $now): array
    {
        $day = $now->toDateString();
        $tasks = app(TaskScopeService::class)->queryFor($user)
            ->where('assignee_id', $user->id)
            ->whereIn('id', $selection['tasks'])
            ->whereIn('status', [TaskStatus::TODO, TaskStatus::IN_PROGRESS, TaskStatus::BLOCKED])
            ->whereDate('due_date', '<=', $day)
            ->orderBy('id')
            ->get(['id', 'due_date', 'status', 'progress_revision', 'updated_at']);
        abort_unless($tasks->count() === count($selection['tasks']), 403);

        // Tasks do not currently have approved category codes. Never infer one from free text.
        $groups = ['today' => [], 'overdue' => []];
        $versions = [];
        foreach ($tasks as $task) {
            $topic = $task->due_date->toDateString() === $day ? 'today' : 'overdue';
            abort_unless(in_array($topic, $menu['topics'], true), 403);
            $status = match ($task->status) {
                TaskStatus::TODO => 'chưa bắt đầu',
                TaskStatus::IN_PROGRESS => 'đang xử lý',
                TaskStatus::BLOCKED => 'đang vướng',
                default => abort(403),
            };
            $groups[$topic][$status] = ($groups[$topic][$status] ?? 0) + 1;
            $versions[] = $task->getAttributes();
        }

        $facts = ['Số việc cá nhân đang mở đã chọn · '.$tasks->count()];
        $slots = ['{count}' => (string) $tasks->count()];
        foreach ($groups as $topic => $statuses) {
            if (! $statuses) {
                continue;
            }
            $parts = [];
            foreach ($statuses as $status => $quantity) {
                $parts[] = "$quantity việc $status";
            }
            $text = implode(', ', $parts);
            $slots['{'.$topic.'}'] = $text;
            $facts[] = ($topic === 'today' ? 'Hạn hôm nay' : 'Quá hạn').' · '.$text;
        }

        return ['facts' => $facts, 'slots' => $slots, 'version' => [$day, $versions]];
    }

    private function reminder(User $user, array $menu, array $selection, CarbonImmutable $now): array
    {
        abort_unless(in_array('care', $menu['topics'], true), 403);
        $member = app(KpsMembershipResolver::class)->activeMembershipFor($user);
        abort_unless($member, 403);
        $access = app(CrmAccess::class);
        $customers = $access->customers($member, 'customers.view');
        $access->ownedBy($customers, $member);
        $today = $now->toDateString();
        $upcoming = $selection['window'] === 'upcoming';
        // The same next appointment and inclusive boundaries as CrmCustomers::index, across all pages.
        $appointment = $customers->join('crm_activities as activity', 'activity.customer_id', '=', 'customer.id')
            ->where('customer.id', $selection['customer'])
            ->where('activity.organization_id', $member->organization_id)
            ->where('activity.kind', 'FOLLOW_UP')
            ->whereBetween('activity.due_on', $upcoming
                ? [$now->addDay()->toDateString(), $now->addDays(7)->toDateString()]
                : [$today, $today])
            ->orderBy('activity.due_on')->orderBy('activity.id')
            ->first(['profile.version', 'profile.owner_membership_id', 'activity.id', 'activity.due_on']);
        abort_unless($appointment, 403);

        return [
            'facts' => ['Mục đích · Nhắc hẹn và xin xác nhận', 'Giọng văn · '.($selection['tone'] === 'friendly' ? 'Thân thiện' : 'Lịch sự')],
            'slots' => [],
            'version' => [$today, $appointment],
        ];
    }
}
