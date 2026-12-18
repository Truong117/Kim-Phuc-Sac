<?php

namespace App\Services\WebsiteLeads;

use App\Enums\NotificationReferenceType;
use App\Enums\UserNotificationType;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WebsiteLead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class WebsiteLeadService
{
    public function __construct(private readonly WebsiteLeadAccess $access, private readonly WebsiteLeadMailer $mailer) {}

    public function route(): object
    {
        return DB::transaction(function (): object {
            $org = $this->access->organization();
            // Serialize initial route creation and ingestion on all supported DBs.
            DB::table('organizations')->where('id', $org->id)->lockForUpdate()->first();
            $source = config('website_leads.source');
            $route = DB::table('website_lead_routes')->where('organization_id', $org->id)->where('source', $source)->first();
            if ($route === null) {
                $default = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower((string) config('website_leads.default_assignee_email'))])->first();
                $assignee = $default === null ? null : $this->access->recipient($default->id);
                DB::table('website_lead_routes')->insert(['organization_id' => $org->id, 'source' => $source,
                    'assignee_user_id' => $assignee?->id, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $route = DB::table('website_lead_routes')->where('organization_id', $org->id)->where('source', $source)->first();
            }

            return $route;
        });
    }

    public function status(): array
    {
        $route = $this->route();
        $owner = $route->assignee_user_id === null ? null : $this->access->recipient((int) $route->assignee_user_id);
        $connection = $this->mailer->connection();

        return ['schema_version' => 1, 'environment' => app()->environment(), 'source' => config('website_leads.source'),
            'enabled' => (bool) config('website_leads.enabled'), 'revision' => (int) $route->revision,
            'assignee' => $this->access->userData($owner), 'assignees' => $this->access->assignees(),
            'from_email' => config('kps_mail.gmail.expected_email'), 'cc_email' => config('website_leads.cc_email'),
            'effective_cc' => $this->mailer->ccEmails(), 'mail_ready' => $this->mailer->enabled() && $connection !== null,
            'mail_connection_status' => $connection === null ? 'not_ready' : 'connected',
            'test_recipient' => app()->environment('production') ? null : config('website_leads.test_recipient'),
            'frontend_url' => $this->frontendUrl()];
    }

    public function configure(int $userId, int $revision): array
    {
        abort_unless($this->access->recipient($userId) !== null, 422, 'ASSIGNEE_NOT_ELIGIBLE');
        $route = $this->route();
        DB::transaction(function () use ($userId, $revision, $route): void {
            $current = DB::table('website_lead_routes')->where('id', $route->id)->lockForUpdate()->first();
            abort_unless($current !== null && (int) $current->revision === $revision, 409, 'ROUTING_CHANGED_RELOAD');
            DB::table('website_lead_routes')->where('id', $route->id)->update(['assignee_user_id' => $userId, 'revision' => $revision + 1, 'updated_at' => now()]);
            // Only previously unassigned requests are caught up. Existing owners and sent mail are preserved.
            foreach (WebsiteLead::query()->where('organization_id', $route->organization_id)->where('source', $route->source)
                ->whereNull('assignee_user_id')->lockForUpdate()->get() as $lead) {
                $recipient = $this->access->recipient($userId);
                abort_unless($recipient !== null, 422, 'ASSIGNEE_NOT_ELIGIBLE');
                $this->queueFirstDelivery($lead, $recipient);
                $lead->save();
                $this->notify($lead);
            }
        });

        return $this->status();
    }

    /** The caller holds the lead lock and has resolved an eligible WordPress recipient. */
    public function queueFirstDelivery(WebsiteLead $lead, User $recipient): void
    {
        abort_unless($lead->assignee_user_id === null && $lead->mail_status === 'waiting_assignment'
            && $lead->mail_attempts === 0 && $lead->source === config('website_leads.source'), 409, 'LEAD_MAIL_PENDING');
        $lead->fill(['assignee_user_id' => $recipient->id, 'mail_status' => 'queued',
            'mail_payload' => ['to' => $recipient->email, 'cc' => $this->mailer->ccEmails(), 'from' => config('kps_mail.gmail.expected_email')],
            'mail_available_at' => now()]);
    }

    /** @return array{0:WebsiteLead,1:bool} */
    public function receive(array $payload): array
    {
        ksort($payload);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $route = $this->route();

        return DB::transaction(function () use ($payload, $hash, $route): array {
            DB::table('website_lead_routes')->where('id', $route->id)->lockForUpdate()->first();
            $existing = WebsiteLead::query()->where('organization_id', $route->organization_id)->where('source', $route->source)->where('event_id', $payload['event_id'])->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'EVENT_CONTENT_CHANGED');

                return [$existing, false];
            }
            $current = DB::table('website_lead_routes')->where('id', $route->id)->first();
            $owner = $current->assignee_user_id === null ? null : $this->access->recipient((int) $current->assignee_user_id);
            $lead = WebsiteLead::query()->create(['organization_id' => $route->organization_id, 'source' => $route->source,
                'event_id' => $payload['event_id'], 'wp_record_id' => $payload['wp_record_id'], 'payload_hash' => $hash,
                'name' => $payload['name'], 'phone' => $payload['phone'], 'product_slug' => $payload['product_slug'], 'product_name' => $payload['product_name'],
                'consent' => true, 'submitted_at' => CarbonImmutable::parse($payload['created_at'])->utc(),
                'is_test' => ! app()->environment('production') || $payload['is_test'], 'assignee_user_id' => $owner?->id,
                'status' => 'NEW', 'mail_status' => $owner === null ? 'waiting_assignment' : 'queued', 'mail_available_at' => now(),
                'mail_payload' => ['to' => $owner?->email, 'cc' => $this->mailer->ccEmails(), 'from' => config('kps_mail.gmail.expected_email')]]);
            if ($owner !== null) {
                $this->notify($lead);
            }

            return [$lead, true];
        });
    }

    public function notify(WebsiteLead $lead): void
    {
        UserNotification::query()->create(['recipient_user_id' => $lead->assignee_user_id, 'actor_user_id' => null,
            'type' => UserNotificationType::WEBSITE_CONSULTATION, 'reference_type' => NotificationReferenceType::WEBSITE_LEAD, 'reference_id' => $lead->id,
            'title' => ($lead->is_test ? '[TEST] ' : '').'Có yêu cầu tư vấn mới từ website',
            'message' => 'Yêu cầu '.$this->code($lead).'. Mở hồ sơ để tiếp nhận và tư vấn.']);
    }

    public function code(WebsiteLead $lead): string
    {
        return 'TV-'.str_pad((string) $lead->id, 6, '0', STR_PAD_LEFT);
    }

    public function frontendUrl(): ?string
    {
        $url = rtrim((string) config('website_leads.frontend_url'), '/');
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        if (($parts['scheme'] ?? '') !== 'https' && ! (app()->environment(['testing', 'local']) && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true))) {
            return null;
        }

        return $url;
    }

    public function data(WebsiteLead $lead, bool $receiptOnly = false): array
    {
        $base = ['id' => $lead->id, 'code' => $this->code($lead), 'status' => $lead->status, 'mail_status' => $lead->mail_status,
            'detail_url' => $this->frontendUrl() === null ? null : $this->frontendUrl().'/website-leads/'.$lead->id, 'is_test' => $lead->is_test];

        if ($receiptOnly) {
            // WordPress v1 recognizes only NEW, IN_PROGRESS and COMPLETED. Both closed outcomes are terminal.
            if ($lead->status === 'NO_INTEREST') {
                $base['status'] = 'COMPLETED';
            }

            return $base;
        }

        return [...$base, 'revision' => (int) $lead->revision, 'name' => $lead->name, 'phone' => $lead->phone, 'product_name' => $lead->product_name,
            'source' => $lead->source, 'assignee' => $this->access->userData($lead->assignee), 'note' => $lead->note,
            'created_at' => $lead->created_at?->utc()->toIso8601String(), 'submitted_at' => $lead->submitted_at?->toIso8601String(), 'mail_error_code' => $lead->mail_error_code];
    }
}
