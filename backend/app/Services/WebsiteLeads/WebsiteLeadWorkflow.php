<?php

namespace App\Services\WebsiteLeads;

use App\Models\User;
use App\Models\WebsiteLead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class WebsiteLeadWorkflow
{
    public function __construct(
        private readonly WebsiteLeadAccess $access,
        private readonly WebsiteLeadService $service,
        private readonly WebsiteLeadCrm $crm,
    ) {}

    public function detail(User $user, int $id): array
    {
        $lead = $this->access->visible($user)->with('assignee')->findOrFail($id);
        $data = $this->service->data($lead);
        if (! $this->access->workflowReady()) {
            return [...$data, 'history' => [], 'crm' => ['can_create' => false, 'customer' => null, 'matches' => [], 'blocked' => true]];
        }
        $crm = $this->crm->describe($user, $lead);
        $history = DB::table('website_lead_events as event')
            ->leftJoin('users as actor', 'actor.id', '=', 'event.actor_user_id')
            ->leftJoin('users as assignee', 'assignee.id', '=', 'event.assignee_user_id')
            ->where('event.website_lead_id', $lead->id)->where('event.revision', '<=', $lead->revision)
            ->orderByDesc('event.revision')
            ->get(['event.action', 'event.created_at', 'event.status', 'event.note', 'actor.name as actor_name', 'assignee.name as assignee_name'])
            ->map(fn (object $event) => [
                'action' => $event->action,
                'actor_name' => $event->actor_name,
                'created_at' => CarbonImmutable::parse($event->created_at)->utc()->toIso8601String(),
                'status' => $event->status,
                'note' => $event->note,
                'assignee_name' => $event->assignee_name,
                // Never reveal a customer outside the CRM scope through the activity feed.
                'customer_id' => $event->action === 'LINKED' ? ($crm['customer']['id'] ?? null) : null,
            ]);

        return [...$data, 'history' => $history, 'crm' => $crm];
    }

    public function update(User $user, int $id, array $data): void
    {
        DB::transaction(function () use ($user, $id, $data): void {
            $lead = $this->lock($user, $id, $data);
            if (isset($data['assignee_user_id'])) {
                abort_unless($this->access->allowed($user, 'manage'), 403);
                $this->assign($user, $lead, (int) $data['assignee_user_id']);

                return;
            }
            $lead->status = $data['status'];
            if (array_key_exists('note', $data)) {
                $lead->note = $data['note'];
            }
            if ($lead->isDirty(['status', 'note'])) {
                $this->record($lead, $user, 'UPDATED', ['status' => $lead->status, 'note' => $lead->note]);
            }
        });
    }

    private function assign(User $user, WebsiteLead $lead, int $assigneeId): void
    {
        if ((int) $lead->assignee_user_id === $assigneeId) {
            return;
        }
        abort_if($lead->customer_id !== null, 409, 'LEAD_ALREADY_LINKED');
        abort_if(in_array($lead->mail_status, ['queued', 'sending'], true), 409, 'LEAD_MAIL_PENDING');
        abort_unless($this->access->internalAssignees()->whereKey($assigneeId)->exists(), 422, 'ASSIGNEE_NOT_ELIGIBLE');

        // Only the first assignment can release a deferred delivery. Never re-address or replay mail.
        if ($lead->mail_status === 'waiting_assignment') {
            $recipient = $this->access->recipient($assigneeId);
            abort_unless($recipient !== null, 409, 'LEAD_MAIL_RECIPIENT_REQUIRED');
            $this->service->queueFirstDelivery($lead, $recipient);
        }
        $lead->assignee_user_id = $assigneeId;
        $this->record($lead, $user, 'ASSIGNED', ['assignee_user_id' => $assigneeId]);
        $this->service->notify($lead);
    }

    public function customer(User $user, int $id, array $data): void
    {
        DB::transaction(function () use ($user, $id, $data): void {
            $lead = $this->lock($user, $id, $data);
            $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
            if ($lead->customer_id !== null) {
                abort_unless($customerId === $lead->customer_id && $this->crm->describe($user, $lead)['customer'] !== null, 409, 'LEAD_ALREADY_LINKED');

                return;
            }
            $lead->customer_id = $this->crm->link($user, $lead, $customerId, $data['name'] ?? null);
            $this->record($lead, $user, 'LINKED', ['customer_id' => $lead->customer_id]);
        });
    }

    /** Called inside the CRM consultation transaction. Keep private activity details in CRM. */
    public function completeForConsultation(User $user, int $customerId, int $id, int $revision): void
    {
        $lead = $this->lock($user, $id, ['expected_revision' => $revision]);
        abort_unless($lead->customer_id === $customerId, 409, 'LEAD_CUSTOMER_MISMATCH');
        abort_unless(in_array($lead->status, WebsiteLead::OPEN_STATUSES, true), 409, 'LEAD_ALREADY_CLOSED');

        $lead->status = 'COMPLETED';
        $this->record($lead, $user, 'UPDATED', ['status' => $lead->status]);
    }

    private function lock(User $user, int $id, array $data): WebsiteLead
    {
        $lead = $this->access->visible($user)->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless($this->access->allowed($user, 'manage')
            || ((int) $lead->assignee_user_id === (int) $user->id && $this->access->allowed($user, 'receive')), 403);
        abort_unless($this->access->workflowReady(), 503, 'LEAD_WORKFLOW_NOT_READY');
        abort_if(isset($data['expected_revision']) && (int) $data['expected_revision'] !== $lead->revision, 409, 'LEAD_CHANGED_RELOAD');

        return $lead;
    }

    private function record(WebsiteLead $lead, User $actor, string $action, array $changes): void
    {
        $lead->revision++;
        $lead->save();
        DB::table('website_lead_events')->insert([
            'website_lead_id' => $lead->id, 'revision' => $lead->revision, 'actor_user_id' => $actor->id,
            'action' => $action, 'created_at' => now(), ...$changes,
        ]);
    }
}
