<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;

class KpsMembershipResolver
{
    public const ORGANIZATION_CODE = 'KPS';

    public const READ_SNAPSHOT = 'kps_verified_read_membership';

    /**
     * @param  array<int|string, mixed>  $relations
     */
    public function activeMembershipFor(User $user, array $relations = []): ?OrganizationMembership
    {
        $snapshot = app()->bound('request') ? request()->attributes->get(self::READ_SNAPSHOT) : null;
        if ($snapshot instanceof OrganizationMembership && (string) $snapshot->user_id === (string) $user->getKey()) {
            // Only reuse the complete set of grants. A primary-role constraint (e.g.
            // /auth/me) must never restrict authorization or inherit other roles.
            if ($relations === ['roles.permissions']) {
                return clone $snapshot->loadMissing('roles.permissions');
            }

            return $snapshot->withoutRelations()->load($relations);
        }

        return $user
            ->organizationMemberships()
            ->where('is_default', true)
            ->where('is_active', true)
            ->whereHas('organization', function ($query): void {
                $query
                    ->where('code', self::ORGANIZATION_CODE)
                    ->where('is_active', true);
            })
            ->with($relations)
            ->first();
    }

    public function activeOrganization(): ?Organization
    {
        return Organization::query()
            ->where('code', self::ORGANIZATION_CODE)
            ->where('is_active', true)
            ->first();
    }

    public function activeOrganizationOrFail(): Organization
    {
        return Organization::query()
            ->where('code', self::ORGANIZATION_CODE)
            ->where('is_active', true)
            ->firstOrFail();
    }
}
