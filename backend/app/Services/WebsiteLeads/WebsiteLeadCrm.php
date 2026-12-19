<?php

namespace App\Services\WebsiteLeads;

use App\Models\OrganizationMembership;
use App\Models\User;
use App\Models\WebsiteLead;
use App\Services\Crm\CrmAccess;
use App\Services\Crm\CrmCustomers;
use App\Services\CustomerCare;
use App\Services\KpsMembershipResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WebsiteLeadCrm
{
    public function __construct(
        private readonly KpsMembershipResolver $memberships,
        private readonly CrmAccess $crm,
        private readonly CrmCustomers $customers,
        private readonly WebsiteLeadAccess $access,
        private readonly WebsiteLeadService $leads,
    ) {}

    /** The caller has already selected the request through WebsiteLeadAccess::visible. */
    public function describe(User $user, WebsiteLead $lead): array
    {
        $blocked = ['can_create' => false, 'customer' => null, 'matches' => [], 'blocked' => true];
        $member = $this->crm->ready() ? $this->member($user, $lead) : null;
        if (! $member) {
            return $blocked;
        }
        if ($lead->customer_id !== null) {
            $customer = $this->customer($member, (int) $lead->customer_id);

            return [...$blocked, 'customer' => $customer, 'blocked' => ! $customer];
        }
        if (! $lead->assignee_user_id || $lead->status === 'NO_INTEREST'
            || (! $this->access->allowed($user, 'manage') && ! $this->access->allowed($user, 'receive'))) {
            return $blocked;
        }

        try {
            $id = $this->phoneMatch($lead);
        } catch (ValidationException) {
            // An older request can contain a phone number that CRM cannot normalize.
            return $blocked;
        }
        if ($id === null) {
            $canCreate = $this->creationOwner($member, $lead) !== null;

            return [...$blocked, 'can_create' => $canCreate, 'blocked' => ! $canCreate];
        }
        $customer = $this->customer($member, $id);
        if (! $customer) {
            return $blocked;
        }
        $canLink = $this->crm->customers($member, 'customers.update')->where('customer.id', $id)->exists();

        return [...$blocked, 'matches' => [[...$customer, 'can_link' => $canLink]], 'blocked' => ! $canLink];
    }

    /** The caller locks the authorized request, checks its revision and saves the returned ID in the same transaction. */
    public function link(User $user, WebsiteLead $lead, ?int $customerId, ?string $name): int
    {
        abort_unless($this->crm->ready(), 409, 'CRM_NOT_READY');
        $member = $this->member($user, $lead);
        abort_unless($member, 403);
        abort_if($lead->customer_id !== null || ! $lead->assignee_user_id || $lead->status === 'NO_INTEREST',
            409, 'Yêu cầu chưa có người phụ trách, không còn nhu cầu hoặc đã liên kết hồ sơ.');

        // Lock the existing identity for a link. On create, CustomerCare enforces the unique
        // organization + identity constraint without taking a gap lock on a missing contact.
        if ($this->phoneMatch($lead, lock: $customerId !== null) !== $customerId) {
            throw ValidationException::withMessages(['customer_id' => 'Hãy tải lại và xác nhận hồ sơ trùng số điện thoại của yêu cầu.']);
        }
        if ($customerId !== null) {
            $this->customers->linkWebsiteLead($member, $customerId);

            return $customerId;
        }

        $owner = $this->creationOwner($member, $lead);
        abort_unless($owner, 403);
        $id = $this->customers->create($member, [
            'request_key' => (string) Str::uuid(), 'name' => $name ?? $lead->name,
            'channel' => 'PHONE', 'contact' => $lead->phone,
        ], fromWebsite: true);
        if ($owner !== (int) $member->id) {
            $this->customers->assign($member, $id, [
                'request_key' => (string) Str::uuid(), 'membership_id' => $owner, 'version' => 1,
                'reason' => 'Giao cho người phụ trách yêu cầu tư vấn từ website.',
            ]);
        }

        return $id;
    }

    private function canViewLeads(User $user): bool
    {
        return config('website_leads.enabled') && config('website_leads.organization_code') === KpsMembershipResolver::ORGANIZATION_CODE
            && $this->access->workflowReady() && Schema::hasTable('website_lead_routes') && $this->access->allowed($user, 'view');
    }

    public function preferAssigned(User $user): bool
    {
        return $this->canViewLeads($user) && $this->access->allowed($user, 'receive') && ! $this->access->allowed($user, 'manage');
    }

    public function forCustomer(OrganizationMembership $member, int $customerId): array
    {
        if (! $this->canViewLeads($member->user)) {
            return [];
        }

        $leads = $this->access->visible($member->user)->where('organization_id', $member->organization_id)
            ->where('customer_id', $customerId)
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', WebsiteLead::OPEN_STATUSES)
            ->latest('id')->limit(50)->get(['id', 'revision', 'status']);

        // visible() already limits non-managers to requests assigned to them.
        $canComplete = $leads->whereIn('status', WebsiteLead::OPEN_STATUSES)->isNotEmpty()
            && $this->crm->canConsult($member)
            && ($this->access->allowed($member->user, 'manage') || $this->access->allowed($member->user, 'receive'));

        return $leads->map(fn (WebsiteLead $lead) => [
            'id' => (int) $lead->id, 'code' => $this->leads->code($lead),
            'status' => $lead->status, 'revision' => $lead->revision,
            'can_complete' => $canComplete && in_array($lead->status, WebsiteLead::OPEN_STATUSES, true),
        ])->all();
    }

    private function member(User $user, WebsiteLead $lead): ?OrganizationMembership
    {
        if (! array_key_exists('customer_id', $lead->getAttributes())) {
            return null;
        }
        $member = $this->memberships->activeMembershipFor($user);

        return $member && (int) $member->organization_id === (int) $lead->organization_id
            && $this->crm->scopes($member, 'customers.view') !== [] ? $member : null;
    }

    private function creationOwner(OrganizationMembership $member, WebsiteLead $lead): ?int
    {
        if ($this->crm->scopes($member, 'customers.create') === []) {
            return null;
        }
        if ((int) $member->user_id === (int) $lead->assignee_user_id) {
            return (int) $member->id;
        }
        $id = $this->crm->assignees($member)->where('membership.user_id', $lead->assignee_user_id)->value('membership.id');

        return $id === null ? null : (int) $id;
    }

    private function customer(OrganizationMembership $member, int $id): ?array
    {
        $customer = $this->crm->customers($member, 'customers.view')->where('customer.id', $id)->first(['customer.name']);

        return $customer ? ['id' => $id, 'code' => 'KH-'.$id, 'name' => $customer->name] : null;
    }

    private function phoneMatch(WebsiteLead $lead, bool $lock = false): ?int
    {
        $phone = CustomerCare::normalizeContact($lead->phone, 'phone');
        if (! str_starts_with($phone ?? '', 'phone:')) {
            throw ValidationException::withMessages(['phone' => 'Số điện thoại chưa hợp lệ.']);
        }
        $contact = DB::table('care_customer_contacts')->where('organization_id', $lead->organization_id)
            ->where('identity_hash', hash('sha256', $phone));
        if ($lock) {
            $contact->lockForUpdate();
        }
        $id = $contact->value('customer_id');

        return $id === null ? null : (int) $id;
    }
}
