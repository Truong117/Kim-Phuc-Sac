<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Models\WebsiteLead;
use App\Models\WorkReportAnalysis;
use App\Services\AI\AiCostSummary;
use App\Services\AI\PersonalWeeklyReport;
use App\Services\AI\WorkReportAnalysisService;
use App\Services\AI\WorkReportSnapshot;
use App\Services\Crm\CrmCustomers;
use App\Services\DashboardService;
use App\Services\KpsMembershipResolver;
use App\Services\TaskScopeService;
use App\Services\WebsiteLeads\WebsiteLeadAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Project only the fields used on a card. All scopes come from the authenticated viewer. */
final class AssistantQueries
{
    public function read(User $viewer, array $input, CarbonImmutable $now): array
    {
        $member = app(KpsMembershipResolver::class)->activeMembershipFor($viewer);
        abort_unless($member, 403);
        $topic = $input['topic'];
        $day = $now->toDateString();
        switch ($topic) {
            case 'today':
            case 'overdue':
            case 'department':
                $tasks = app(TaskScopeService::class)->queryFor($viewer)
                    ->where('status', '!=', 'COMPLETED')
                    ->whereDate('due_date', $topic === 'today' ? '=' : '<', $day);
                if ($topic === 'department') {
                    abort_unless($member->department_id, 403);
                    $tasks->where('department_id', $member->department_id);
                } else {
                    $tasks->where('assignee_id', $viewer->id);
                }
                $page = $tasks->orderBy('due_date')->orderBy('id')->paginate(15, ['id', 'title', 'due_date']);
                $rows = $page->getCollection()->map(fn ($task) => [
                    'label' => $task->title, 'detail' => $task->due_date->format('d/m/Y'), 'to' => '/tasks/'.$task->id,
                ]);

                return ['total' => $page->total(), 'pages' => $page->lastPage(), 'rows' => $rows];

            case 'leads':
            case 'unassigned':
                $leads = app(WebsiteLeadAccess::class)->visible($viewer)->where('is_test', false);
                if ($topic === 'unassigned') {
                    $leads->whereNull('assignee_user_id')->whereIn('status', WebsiteLead::OPEN_STATUSES);
                } else {
                    $leads->where('assignee_user_id', $viewer->id)->where('status', 'NEW');
                }
                $page = $leads->orderByRaw('COALESCE(submitted_at, created_at) ASC')->orderBy('id')
                    ->paginate(15, ['id', 'product_name', 'submitted_at', 'created_at']);
                $rows = $page->getCollection()->map(fn ($lead) => [
                    'label' => sprintf('TV-%06d', $lead->id),
                    'detail' => trim($lead->product_name.' · '.($lead->submitted_at ?? $lead->created_at)?->setTimezone($now->timezone)->format('d/m H:i')),
                    'to' => '/website-leads/'.$lead->id,
                ]);

                return ['total' => $page->total(), 'pages' => $page->lastPage(), 'rows' => $rows];

            case 'care':
                $page = app(CrmCustomers::class)->index($member, null, $input['window'] ?? 'today', true);

                return ['total' => $page['total'], 'pages' => $page['last_page'], 'rows' => array_map(fn ($customer) => [
                    'label' => $customer['code'],
                    'detail' => CarbonImmutable::parse($customer['next_follow_up']['due_on'])->format('d/m/Y'),
                    'to' => '/customers/'.$customer['id'],
                ], $page['data'])];

            case 'report':
            case 'progress':
                return $this->reporting($viewer, $topic);

            case 'week':
                $weekly = app(PersonalWeeklyReport::class);
                $rows = [];
                foreach (array_slice($weekly->periods($viewer), 0, 3) as $period) {
                    $end = $period['end_date'];
                    $summary = $weekly->read($viewer, $end);
                    $rows[] = [
                        'label' => $period['start_date'].' – '.$end, 'status' => $summary['status'],
                        'to' => '/reports/my-summary?view=week&days=7&end='.$end,
                    ];
                }

                return ['rows' => $rows];

            case 'history':
                return $this->history($viewer, (int) ($input['days'] ?? 7));

            case 'costs':
                $usage = app(AiCostSummary::class)->read($member->organization_id, $now->startOfMonth(), $now, []);

                return ['cost' => $usage['summary']['estimated_cost_microusd'] / 1000000,
                    'reserved' => $usage['summary']['reserved_cost_microusd'] / 1000000,
                    'missing' => $usage['summary']['missing_usage'], 'to' => '/ai/costs'];

            case 'help':
                return [];
        }
        abort(403);
    }

    private function reporting(User $viewer, string $topic): array
    {
        $dashboard = app(DashboardService::class)->overview($viewer);
        if ($topic === 'report') {
            $report = $dashboard['self_report'];
            abort_unless($report, 403);
            $actions = $report['actions'];

            return ['state' => $report['state'], 'cutoff' => $report['cutoff_at'],
                'editable' => $actions['can_edit'],
                'to' => $actions['can_create'] ? '/reports/new' : ($actions['can_view'] ? '/reports/'.$report['report_id'] : null)];
        }
        abort_unless(in_array($dashboard['mode'], ['organization', 'department'], true), 403);
        $rows = [];
        if ($dashboard['is_working_day']) {
            foreach ($dashboard['group_breakdown'] as $group) {
                $counts = $group['reporting'];
                $rows[] = ['label' => $group['group']['name'] ?? null, 'detail' => $counts['submitted'].'/'.$counts['expected']];
            }
            foreach ($dashboard['people_progress'] as $person) {
                if ($person['report_state'] === 'missing') {
                    $rows[] = ['label' => $person['employee']['name']];
                }
            }
        }

        return ['working' => $dashboard['is_working_day'], 'cutoff' => $dashboard['cutoff_at'],
            'counts' => $dashboard['reporting'], 'rows' => $rows, 'to' => '/'];
    }

    private function history(User $viewer, int $days): array
    {
        $scope = app(WorkReportSnapshot::class)->scope($viewer);
        $ids = WorkReportAnalysis::query()->where('organization_id', $scope['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($scope))->where('days', $days)
            ->orderByDesc('end_date')->orderByDesc('id')->limit(20)->pluck('id');
        $rows = [];
        $service = app(WorkReportAnalysisService::class);
        foreach ($ids as $id) {
            try {
                $run = $service->show($viewer, $id);
            } catch (NotFoundHttpException|ModelNotFoundException) {
                continue;
            }
            $query = http_build_query([
                'view' => match ($days) {
                    1 => 'daily', 7 => 'week', 30 => 'month'
                },
                'days' => $days, 'end' => $run->end_date->toDateString(),
                'analysis' => $id, 'department' => $run->department_id,
            ]);
            $rows[] = [
                'label' => $run->start_date->format('d/m/Y').' – '.$run->end_date->format('d/m/Y'),
                'detail' => '#'.$id, 'status' => $run->status, 'to' => '/ai/insights?'.$query,
            ];
            if (count($rows) === 5) {
                break;
            }
        }

        return ['rows' => $rows];
    }
}
