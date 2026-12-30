<?php

namespace App\Http\Controllers;

use App\Enums\DataScope;
use App\Models\User;
use App\Services\AI\AiReportAccess;
use App\Services\Assistant\AssistantAccess;
use App\Services\AuthorizationService;
use App\Services\ReportParticipationService;
use App\Services\Social\Analytics\FacebookAnalyticsAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class NavigationController extends Controller
{
    private const NAVIGATION_PERMISSIONS = [
        'dashboard' => 'dashboard.view',
        'reports.new' => 'reports.create',
        'reports.history' => 'reports.view',
        'tasks' => 'tasks.view',
        'weekly-plans' => 'weekly_plans.view',
        'customers' => 'customers.view',
        'website-leads' => 'leads.website.view',
        'products' => 'products.view',
        'orders' => 'orders.view',
        'ai.dashboard' => 'ai.dashboard.view',
        'ai.insights' => 'ai.insights.view',
        'ai.costs' => 'ai.insights.view',
        'ai.assistant' => 'ai.assistant.use',
        'employees' => 'users.view',
        'integrations' => 'integrations.view',
        'settings' => 'settings.view',
    ];

    public function __invoke(
        Request $request,
        AuthorizationService $authorization,
        ReportParticipationService $reportParticipation,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $items = [];
        $canReadAiReports = null;

        foreach (self::NAVIGATION_PERMISSIONS as $navigationKey => $permission) {
            if ($navigationKey === 'reports.new' && ! $reportParticipation->isParticipant($user)) {
                continue;
            }

            $isAllowed = $authorization->allows($user, $permission);
            if ($navigationKey === 'ai.assistant') {
                $isAllowed = $isAllowed && app(AssistantAccess::class)->enabled($user);
            }
            if ($navigationKey === 'website-leads') {
                $isAllowed = $isAllowed && config('website_leads.enabled') && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes');
            }
            if ($navigationKey === 'ai.insights') {
                $isAllowed = $isAllowed && ($canReadAiReports ??= app(AiReportAccess::class)->allows($user))
                    && $authorization->allows($user, 'reports.view');
            }
            if ($navigationKey === 'ai.costs') {
                $isAllowed = $isAllowed && ($canReadAiReports ??= app(AiReportAccess::class)->allows($user))
                    && in_array($authorization->scopeFor($user, 'reports.view'), [DataScope::ORGANIZATION, DataScope::ALL], true);
            }
            if ($navigationKey === 'weekly-plans') {
                $isAllowed = $isAllowed && in_array(
                    $authorization->scopeFor($user, $permission),
                    [DataScope::ORGANIZATION, DataScope::ALL],
                    true,
                );
            }

            if ($isAllowed) {
                $items[] = $navigationKey;
            }
        }

        if (app(FacebookAnalyticsAccess::class)->visible($user)) {
            $items[] = 'social.analytics';
        }

        return response()->json(['items' => $items]);
    }
}
