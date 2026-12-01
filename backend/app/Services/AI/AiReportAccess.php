<?php

namespace App\Services\AI;

use App\Models\User;
use App\Services\KpsMembershipResolver;

final class AiReportAccess
{
    public function allows(User $user): bool
    {
        return app(KpsMembershipResolver::class)->activeMembershipFor($user, ['roles'])?->roles
            ->contains(fn ($role) => in_array($role->code, ['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT'], true)) ?? false;
    }
}
