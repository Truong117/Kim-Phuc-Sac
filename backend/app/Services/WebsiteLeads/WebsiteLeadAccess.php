<?php

namespace App\Services\WebsiteLeads;

use App\Enums\DataScope;
use App\Models\Organization;
use App\Models\User;
use App\Models\WebsiteLead;
use App\Services\AuthorizationService;
use App\Services\KpsMembershipResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class WebsiteLeadAccess
{
    public function __construct(private readonly KpsMembershipResolver $memberships) {}

    public function organization(): Organization
    {
        return Organization::query()->where('code', config('website_leads.organization_code'))->where('code', 'KPS')->where('is_active', true)->firstOrFail();
    }

    public function allowed(User $user, string $action): bool
    {
        // A fresh resolver deliberately avoids stale grants in a long-lived worker.
        $authorization = new AuthorizationService($this->memberships);

        return $authorization->allows($user, 'leads.website.'.$action)
            && ($action !== 'manage' || in_array($authorization->scopeFor($user, 'leads.website.manage'), [DataScope::ORGANIZATION, DataScope::ALL], true));
    }

    public function workflowReady(): bool
    {
        return Schema::hasColumns('website_leads', ['revision', 'customer_id']) && Schema::hasTable('website_lead_events');
    }

    /** Internal assignment grants access only. The WordPress recipient allowlist remains separate. */
    public function internalAssignees(): Builder
    {
        return User::query()->select(['id', 'name', 'email'])->whereHas('organizationMemberships', fn (Builder $query) => $query
            ->where('organization_id', $this->organization()->id)->where('is_active', true)->where('is_default', true)
            ->whereHas('roles.permissions', fn (Builder $permissions) => $permissions->where('code', 'leads.website.receive'))
            ->whereHas('roles.permissions', fn (Builder $permissions) => $permissions->where('code', 'leads.website.view')));
    }

    public function recipient(int $id): ?User
    {
        $user = User::query()->find($id);
        $member = $user === null ? null : $this->memberships->activeMembershipFor($user);
        if ($user === null || $member === null || (int) $member->organization_id !== (int) $this->organization()->id
            || ! $this->allowed($user, 'receive') || ! $this->emailAllowed($user)) {
            return null;
        }

        return $user;
    }

    public function emailAllowed(User $user): bool
    {
        return filter_var($user->email, FILTER_VALIDATE_EMAIL)
            && (app()->environment('production') || mb_strtolower($user->email) === mb_strtolower((string) config('website_leads.test_recipient')));
    }

    public function assignees(): array
    {
        return User::query()->whereHas('organizationMemberships', fn ($query) => $query
            ->where('organization_id', $this->organization()->id)->where('is_active', true)->where('is_default', true))
            ->orderBy('name')->get()->filter(fn (User $user) => $this->recipient($user->id) !== null)
            ->map(fn (User $user) => $this->userData($user))->values()->all();
    }

    public function userData(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    public function visible(User $user): Builder
    {
        abort_unless(config('website_leads.enabled') && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes') && $this->allowed($user, 'view'), 403);
        $query = WebsiteLead::query()->where('organization_id', $this->organization()->id);

        return $this->allowed($user, 'manage') ? $query : $query->where('assignee_user_id', $user->id);
    }
}
