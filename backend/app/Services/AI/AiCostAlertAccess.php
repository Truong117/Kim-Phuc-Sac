<?php

namespace App\Services\AI;

use App\Enums\DataScope;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\KpsMembershipResolver;
use App\Services\Mail\ReportEmailPolicy;

final class AiCostAlertAccess
{
    public function organization(User $user): int
    {
        $member = app(KpsMembershipResolver::class)->activeMembershipFor($user, ['roles']);
        $auth = new AuthorizationService(app(KpsMembershipResolver::class));
        abort_unless($member && app(AiReportAccess::class)->allows($user) && $auth->allows($user, 'ai.insights.view')
            && in_array($auth->scopeFor($user, 'reports.view'), [DataScope::ORGANIZATION, DataScope::ALL], true), 403);

        return (int) $member->organization_id;
    }

    public function recipients(int $organization): array
    {
        $users = OrganizationMembership::query()->where('organization_id', $organization)->where('is_active', true)->where('is_default', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('roles.code', ['ADMIN', 'EXECUTIVE_ASSISTANT']))->with('user')->orderBy('user_id')->get();
        $result = $seen = [];
        foreach ($users as $member) {
            $user = $member->user;
            if ($user === null || ReportEmailPolicy::reason($user->email) !== null) {
                continue;
            }
            try {
                if ($this->organization($user) !== $organization) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $email = mb_strtolower(trim($user->email));
            if (! isset($seen[$email])) {
                $result[] = $user;
                $seen[$email] = true;
            }
        }

        return $result;
    }

    public function recipient(int $organization, int $id): bool
    {
        return collect($this->recipients($organization))->contains(fn ($user) => (int) $user->id === $id);
    }
}
