<?php

namespace App\Services\WebsiteLeads;

use App\Models\MailConnection;
use App\Models\WebsiteLead;
use App\Services\Mail\MailConfiguration;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\MailTransportRegistry;
use App\Services\Mail\OutboundMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** System-owned website delivery; never borrows an administrator's compose session. */
class WebsiteLeadMailer
{
    public function __construct(private readonly WebsiteLeadAccess $access, private readonly MailConfiguration $configuration, private readonly MailTransportRegistry $transports) {}

    public function enabled(): bool
    {
        return config('website_leads.enabled') && config('website_leads.mail_enabled') && config('kps_mail.enabled') && config('kps_mail.send_enabled');
    }

    public function ccEmails(): array
    {
        // A staging credential can never send a copy to the production mailbox.
        $cc = mb_strtolower((string) config('website_leads.cc_email'));

        return filter_var($cc, FILTER_VALIDATE_EMAIL)
            && (app()->environment('production') || $cc === mb_strtolower((string) config('website_leads.test_recipient'))) ? [$cc] : [];
    }

    public function connection(): ?MailConnection
    {
        if (! Schema::hasTable('mail_connections') || ! $this->configuration->ready()
            || mb_strtolower((string) config('kps_mail.gmail.expected_email')) !== 'kimphucsac@gmail.com') {
            return null;
        }

        return MailConnection::query()->where('organization_id', $this->access->organization()->id)->where('status', 'connected')
            ->where('provider', config('kps_mail.transport'))->get()->first(fn (MailConnection $connection) => mb_strtolower((string) $connection->email) === 'kimphucsac@gmail.com'
                && hash_equals($this->configuration->fingerprint(), (string) $connection->configuration_hash));
    }

    public function processPending(int $limit = 3): int
    {
        if (! $this->enabled() || ! Schema::hasTable('website_leads')) {
            return 0;
        }
        $query = WebsiteLead::query()->where('organization_id', $this->access->organization()->id)->where('source', config('website_leads.source'));
        (clone $query)->where('mail_status', 'sending')->where('mail_started_at', '<', now()->subMinutes(5))
            ->update(['mail_status' => 'unknown', 'mail_error_code' => 'PROCESS_INTERRUPTED', 'updated_at' => now()]);
        if ($this->connection() === null) {
            return 0;
        }
        $ids = (clone $query)->where('mail_status', 'queued')->where('mail_available_at', '<=', now())
            ->orderBy('id')->limit(max(1, min(10, $limit)))->pluck('id');
        foreach ($ids as $id) {
            $this->process((int) $id);
        }

        return $ids->count();
    }

    public function process(int $id): void
    {
        if (! $this->enabled() || ($connection = $this->connection()) === null) {
            return;
        }
        $lead = DB::transaction(function () use ($id, $connection): ?WebsiteLead {
            $lead = WebsiteLead::query()->where('organization_id', $this->access->organization()->id)
                ->where('source', config('website_leads.source'))->whereKey($id)->lockForUpdate()->first();
            if ($lead === null || $lead->mail_status !== 'queued' || $lead->mail_available_at?->isFuture()) {
                return null;
            }
            $lead->fill(['mail_status' => 'sending', 'mail_started_at' => now(), 'mail_attempts' => $lead->mail_attempts + 1]);
            if ($lead->mail_connection_id === null) {
                $lead->fill(['mail_connection_id' => $connection->id, 'mail_connection_revision' => $connection->revision]);
            }
            $lead->save();

            return $lead;
        });
        if ($lead === null) {
            return;
        }
        try {
            $this->authorize($lead, $connection);
            $payload = $lead->mail_payload;
            $code = 'TV-'.str_pad((string) $lead->id, 6, '0', STR_PAD_LEFT);
            $url = app(WebsiteLeadService::class)->data($lead, true)['detail_url'];
            $text = "Có yêu cầu tư vấn mới từ website.\n\nMã yêu cầu: {$code}\nHọ tên: {$lead->name}\nĐiện thoại: {$lead->phone}\nSản phẩm: {$lead->product_name}\nThời gian: ".$lead->submitted_at->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i')."\n\n";
            if ($url !== null) {
                $text .= "Mở yêu cầu tư vấn (cần đăng nhập): {$url}\n\n";
            }
            if ($lead->is_test) {
                $text .= 'DỮ LIỆU THỬ NGHIỆM – KHÔNG LIÊN HỆ KHÁCH.';
            }
            $receipt = $this->transports->resolve($connection->provider)->send($connection, new OutboundMail(
                id: 'website-'.$lead->event_id, fromEmail: $payload['from'], fromName: $this->configuration->fromName(),
                toEmail: $payload['to'], subject: ($lead->is_test ? '[TEST] ' : '').'[KPS WEB – TƯ VẤN] #'.$code,
                text: $text, html: WebsiteLeadMailPresentation::render($lead, $code, $url), beforeSend: fn () => $this->authorize($lead, $connection), ccEmails: $payload['cc']));
            $this->finish($lead, ['mail_status' => 'accepted', 'mail_provider_message_id' => $receipt, 'mail_accepted_at' => now(), 'mail_error_code' => null]);
        } catch (MailDeliveryException $e) {
            $retry = $e->outcome === 'retry' && $lead->mail_attempts < 3;
            $this->finish($lead, ['mail_status' => $retry ? 'queued' : ($e->outcome === 'unknown' ? 'unknown' : 'failed'),
                'mail_error_code' => $e->errorCode, 'mail_available_at' => now()->addMinutes($lead->mail_attempts)]);
        } catch (Throwable) {
            $this->finish($lead, ['mail_status' => 'unknown', 'mail_error_code' => 'RESULT_REQUIRES_REVIEW']);
        }
    }

    private function authorize(WebsiteLead $lead, MailConnection $connection): void
    {
        $recipient = $lead->assignee_user_id === null ? null : $this->access->recipient((int) $lead->assignee_user_id);
        $payload = $lead->mail_payload;
        if (! $this->enabled() || $recipient === null || $recipient->email !== ($payload['to'] ?? null)
            || ($payload['cc'] ?? null) !== $this->ccEmails() || ($payload['from'] ?? null) !== config('kps_mail.gmail.expected_email')) {
            throw new MailDeliveryException('RECIPIENT_CHANGED_OR_ACCESS_REVOKED');
        }
        $fresh = $this->connection();
        if ($fresh === null || (int) $fresh->id !== (int) $lead->mail_connection_id
            || $fresh->revision !== $lead->mail_connection_revision || $connection->revision !== $fresh->revision) {
            throw new MailDeliveryException('CONNECTION_CHANGED');
        }
    }

    private function finish(WebsiteLead $lead, array $values): void
    {
        WebsiteLead::query()->whereKey($lead->id)->where('mail_status', 'sending')->where('mail_attempts', $lead->mail_attempts)
            ->update([...$values, 'updated_at' => now()]);
    }
}
