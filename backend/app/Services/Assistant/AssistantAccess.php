<?php

namespace App\Services\Assistant;

use App\Enums\DashboardMode;
use App\Enums\DataScope;
use App\Models\User;
use App\Services\AI\AiReportAccess;
use App\Services\AuthorizationService;
use App\Services\Crm\CrmAccess;
use App\Services\DashboardModeResolver;
use App\Services\KpsMembershipResolver;
use App\Services\ReportParticipationService;
use App\Services\WebsiteLeads\WebsiteLeadAccess;
use App\Services\WorkspaceAccessService;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AssistantAccess
{
    public function __construct(
        private AuthorizationService $auth,
        private KpsMembershipResolver $members,
    ) {}

    public function enabled(User $user): bool
    {
        $ids = config('assistant.users', []);

        return app()->environment('staging', 'testing', 'local')
            && config('assistant.enabled')
            && (in_array('*', $ids, true) || in_array((string) $user->id, $ids, true))
            && $this->auth->allows($user, 'ai.assistant.use')
            && in_array('internal', array_column(app(WorkspaceAccessService::class)->forUser($user), 'id'), true);
    }

    public function menu(User $user): array
    {
        abort_unless($this->enabled($user), 403);
        $member = $this->members->activeMembershipFor($user, ['roles', 'department:id,name']);
        abort_unless($member, 403);
        $can = fn (string $permission) => $this->auth->allows($user, $permission);
        $scopes = $this->auth->scopesFor($user, 'tasks.view');
        $has = fn (DataScope $scope) => in_array($scope, $scopes, true);
        $allTasks = $has(DataScope::ALL) || $has(DataScope::ORGANIZATION);
        $department = $member->department_id && ($allTasks || $has(DataScope::DEPARTMENT));
        $tasks = $allTasks || $department || $has(DataScope::SELF) || $has(DataScope::OWN)
            || ($member->location_id && $has(DataScope::LOCATION));
        $mode = null;
        if ($can('dashboard.view')) {
            try {
                $mode = app(DashboardModeResolver::class)->resolve($user, $member);
            } catch (AccessDeniedHttpException) {
                // No usable dashboard scope. Other independent sources may still be available.
            }
        }
        $participant = app(ReportParticipationService::class)->isParticipant($member);
        $reports = $can('reports.view');
        $manager = $reports && $can('ai.insights.view') && app(AiReportAccess::class)->allows($user);
        $leads = config('website_leads.enabled') && $can('leads.website.view')
            && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes');
        $available = [
            'today' => $tasks,
            'overdue' => $tasks,
            'department' => $department,
            'report' => $participant && $reports && $mode,
            'week' => $participant && $reports,
            'progress' => in_array($mode, [DashboardMode::ORGANIZATION, DashboardMode::DEPARTMENT], true),
            'history' => $manager,
            'leads' => $leads && $can('leads.website.receive'),
            'unassigned' => $leads && app(WebsiteLeadAccess::class)->allowed($user, 'manage'),
            'care' => $can('customers.view') && app(CrmAccess::class)->ready(),
            'costs' => $manager && in_array($this->auth->scopeFor($user, 'reports.view'), [DataScope::ORGANIZATION, DataScope::ALL], true),
            'help' => true,
        ];
        $topics = array_values(array_diff(array_keys(array_filter($available)), config('assistant.disabled', [])));
        $roles = $member->roles->pluck('code');
        $order = match (true) {
            $roles->contains('OWNER') => ['progress', 'history', 'unassigned'],
            $roles->contains('ADMIN') => ['costs', 'progress', 'unassigned'],
            $roles->contains('EXECUTIVE_ASSISTANT') => ['progress', 'history', 'unassigned'],
            $roles->contains('SALES_MANAGER') => ['unassigned', 'progress', 'care'],
            $roles->contains('SALES_STAFF') => ['leads', 'care', 'today'],
            $roles->contains('HR_MANAGER') => ['report', 'week', 'help'],
            $roles->contains('DEPARTMENT_MANAGER') => ['progress', 'department', 'report'],
            default => ['today', 'report', 'week'],
        };

        return [
            'topics' => array_values(array_unique(array_intersect([...$order, ...$topics], $topics))),
            'department' => $member->department?->name,
            'organization' => $mode === DashboardMode::ORGANIZATION,
        ];
    }
}
