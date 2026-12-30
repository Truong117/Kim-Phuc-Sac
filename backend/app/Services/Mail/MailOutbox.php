<?php

namespace App\Services\Mail;

use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AI\AiCostAlertMailGuard;
use App\Services\AI\ReportAutomationMailGuard;
use App\Services\Social\Analytics\FacebookSamplingAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class MailOutbox
{
    public function __construct(private readonly MailAccess $access, private readonly MailConfiguration $configuration, private readonly MailTransportRegistry $transports) {}

    public function queueTest(User $actor, int $recipientId, string $requestKey): MailMessage
    {
        return $this->queueMessage($actor, $recipientId, $requestKey, 'test');
    }

    /** @param list<array{recipient_user_id: int, request_key: string}> $requests */
    public function queueMessages(User $actor, array $requests, string $subject, string $body): array
    {
        return DB::transaction(fn (): array => array_map(
            fn (array $request): MailMessage => $this->queueMessage($actor, (int) $request['recipient_user_id'], $request['request_key'], 'internal', $subject, $body),
            $requests,
        ));
    }

    /** Internal-only binding; HTTP compose endpoints cannot supply report mail context. */
    public function queueReportMail(User $actor, int $recipientId, string $requestKey, string $subject, string $body, array $context): MailMessage
    {
        abort_unless(in_array($context['purpose'] ?? null, ['report_email_verification', 'personal_weekly_report'], true), 409);

        return $this->queueMessage($actor, $recipientId, $requestKey, 'internal', $subject, $body, $context);
    }

    public function queueAiCostAlert(User $actor, int $recipientId, string $requestKey, string $subject, string $body, int $deliveryId): MailMessage
    {
        return $this->queueMessage($actor, $recipientId, $requestKey, 'internal', $subject, $body, null, ['delivery_id' => $deliveryId]);
    }

    /** Server-owned context; manual compose cannot create or replay reminder mail. */
    public function queueDailyReportReminder(User $actor, int $recipientId, string $requestKey, string $subject, string $body, array $context): MailMessage
    {
        return $this->queueMessage($actor, $recipientId, $requestKey, DailyReportReminders::KIND, $subject, $body, reminderContext: $context);
    }

    public function queueDailyReportReminderTest(User $actor, int $recipientId, string $requestKey, string $subject, string $body, array $context): MailMessage
    {
        return $this->queueMessage($actor, $recipientId, $requestKey, DailyReportReminderTests::KIND, $subject, $body, reminderContext: $context);
    }

    /** The admin's own mail identity authorizes this automatic notification. */
    public function queueFacebookSamplingAlert(User $admin, string $requestKey, string $body, array $context): MailMessage
    {
        return $this->queueMessage($admin, (int) $admin->id, $requestKey, FacebookSamplingAlert::KIND,
            '[KPS] Tạm dừng lấy mẫu Facebook', $body, facebookContext: $context);
    }

    private function queueMessage(User $actor, int $recipientId, string $requestKey, string $kind, ?string $subject = null, ?string $body = null, ?array $context = null, ?array $alertContext = null, ?array $reminderContext = null, ?array $facebookContext = null): MailMessage
    {
        $membership = $this->access->require($actor);
        $this->configuration->requireReady();
        abort_unless(config('kps_mail.send_enabled'), 503, 'KPS_MAIL_SEND_DISABLED');

        return DB::transaction(function () use ($actor, $recipientId, $requestKey, $membership, $kind, $subject, $body, $context, $alertContext, $reminderContext, $facebookContext): MailMessage {
            Organization::query()->whereKey($membership->organization_id)->lockForUpdate()->firstOrFail();
            $existing = MailMessage::query()->where('organization_id', $membership->organization_id)->where('request_key', $requestKey)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->created_by === (int) $actor->id && (int) $existing->recipient_user_id === $recipientId && $existing->kind === $kind, 409);
                if ($kind !== 'test') {
                    abort_unless($existing->payload['subject'] === $subject && $existing->payload['text'] === $body, 409, 'MAIL_REQUEST_CONTENT_CHANGED');
                    abort_unless(($existing->payload['report_context'] ?? null) === $context, 409, 'MAIL_REQUEST_CONTEXT_CHANGED');
                    abort_unless(($existing->payload['ai_cost_alert_context'] ?? null) === $alertContext, 409, 'MAIL_REQUEST_CONTEXT_CHANGED');
                    abort_unless(($existing->payload['reminder_context'] ?? null) === $reminderContext, 409, 'MAIL_REQUEST_CONTEXT_CHANGED');
                    abort_unless(($existing->payload['facebook_sampling_context'] ?? null) === $facebookContext, 409, 'MAIL_REQUEST_CONTEXT_CHANGED');
                }

                return $existing;
            }
            $recipient = $this->recipient((int) $membership->organization_id, $recipientId);
            if ($kind === 'test' && ! $this->allowedTestEmail($recipient->email)) {
                throw ValidationException::withMessages(['recipient_user_id' => 'Nhân viên này chưa được cho phép nhận thư thử.']);
            }
            $connection = MailConnection::query()->where('organization_id', $membership->organization_id)->where('status', 'connected')->first();
            abort_unless($connection !== null && $connection->provider === config('kps_mail.transport')
                && hash_equals($this->configuration->fingerprint(), (string) $connection->configuration_hash), 409, 'GMAIL_NOT_CONNECTED');

            $message = new MailMessage([
                'organization_id' => $membership->organization_id, 'connection_id' => $connection->id, 'created_by' => $actor->id,
                'recipient_user_id' => $recipientId, 'request_key' => $requestKey, 'kind' => $kind, 'provider' => $connection->provider,
                'connection_revision' => $connection->revision, 'status' => 'queued', 'available_at' => now(),
                'payload' => [...($facebookContext === null ? [] : ['facebook_sampling_context' => $facebookContext]),
                    ...($reminderContext === null ? [] : ['reminder_context' => $reminderContext]), ...($alertContext === null ? [] : ['ai_cost_alert_context' => $alertContext]), ...($kind !== 'test' ? ['layout' => MailPresentation::LAYOUT] : []), ...($context === null ? [] : ['report_context' => $context]), 'to' => $recipient->email, 'from_name' => $this->configuration->fromName(),
                    'subject' => $kind === 'test' ? '[KPS] Kiểm tra kết nối gửi mail' : $subject,
                    'text' => $kind === 'test' ? 'Chào '.$recipient->name.",\n\nĐây là thư kiểm tra kết nối gửi mail từ hệ thống KPS.\n\n".$this->configuration->fromName() : $body],
            ]);
            // MySQL/TiDB TEXT stores at most 65,535 bytes. Encryption and JSON
            // escaping can make a Unicode message much larger than its text.
            if (strlen($message->getAttributes()['payload']) > 65535) {
                throw ValidationException::withMessages(['body' => 'Nội dung thư quá lớn. Hãy rút ngắn nội dung rồi thử lại.']);
            }
            $message->save();

            return $message;
        });
    }

    /** @param list<array{recipient_user_id: int, request_key: string}> $requests */
    public function queueTests(User $actor, array $requests): array
    {
        // Validate and record the whole selection before any provider calls.
        // An invalid recipient rolls back all newly queued messages.
        return DB::transaction(function () use ($actor, $requests): array {
            return array_map(fn (array $request): MailMessage => $this->queueTest($actor, (int) $request['recipient_user_id'], $request['request_key']), $requests);
        });
    }

    public function process(string $id): void
    {
        if (! config('kps_mail.enabled') || ! config('kps_mail.send_enabled') || ! $this->configuration->ready()) {
            return;
        }
        $message = DB::transaction(function () use ($id): ?MailMessage {
            $message = MailMessage::query()->whereKey($id)->lockForUpdate()->first();
            if ($message === null || $message->status !== 'queued') {
                return null;
            }
            if (ReportMailWindow::expiredMessage($message)) {
                $message->fill(['status' => 'cancelled', 'error_code' => ReportMailWindow::EXPIRED])->save();

                return null;
            }
            if ($message->available_at->isFuture()) {
                return null;
            }
            $message->fill(['status' => 'sending', 'started_at' => now(), 'attempts' => $message->attempts + 1])->save();

            return $message;
        });
        if ($message === null) {
            return;
        }
        try {
            if ($message->kind === FacebookSamplingAlert::KIND) {
                app(FacebookSamplingAlert::class)->authorize($message);
            }
            app(DailyReportReminderGuard::class)->authorize($message);
            if (! app(PersonalReportMailGuard::class)->canProcess($message)) {
                $message->fill(['status' => 'queued', 'started_at' => null, 'attempts' => $message->attempts - 1])->save();

                return;
            }
            if (! app(ReportAutomationMailGuard::class)->canProcess($message)) {
                $message->fill(['status' => 'queued', 'started_at' => null, 'attempts' => $message->attempts - 1])->save();

                return;
            }
            if (! app(AiCostAlertMailGuard::class)->canProcess($message)) {
                $message->fill(['status' => 'queued', 'started_at' => null, 'attempts' => $message->attempts - 1])->save();

                return;
            }
            $actor = User::query()->find($message->created_by);
            $membership = $actor === null ? null : $this->access->membership($actor);
            if ($membership === null || (int) $membership->organization_id !== (int) $message->organization_id) {
                throw new MailDeliveryException('SENDER_ACCESS_REVOKED');
            }
            $recipient = $this->recipient((int) $message->organization_id, (int) $message->recipient_user_id);
            $payload = $message->payload;
            if ($recipient->email !== $payload['to'] || ($message->kind === 'test' && ! $this->allowedTestEmail($recipient->email))) {
                throw new MailDeliveryException('RECIPIENT_CHANGED_OR_NOT_ALLOWED');
            }
            $connection = MailConnection::query()->findOrFail($message->connection_id);
            if ((int) $connection->organization_id !== (int) $message->organization_id || $connection->revision !== $message->connection_revision
                || ! hash_equals($this->configuration->fingerprint(), (string) $connection->configuration_hash)
                || $connection->status !== 'connected' || $connection->provider !== $message->provider) {
                throw new MailDeliveryException('CONNECTION_CHANGED');
            }
            $transport = $this->transports->resolve($message->provider);
            $receipt = $transport->send($connection, new OutboundMail($message->id, $connection->email, $payload['from_name'] ?? $this->configuration->fromName(), $payload['to'], $payload['subject'], $payload['text'],
                ($payload['layout'] ?? null) === MailPresentation::LAYOUT ? MailPresentation::render($payload['text']) : null,
                function () use ($message): void {
                    if ($message->kind === FacebookSamplingAlert::KIND) {
                        app(FacebookSamplingAlert::class)->authorize($message);
                    }
                    if (in_array($message->kind, [DailyReportReminders::KIND, DailyReportReminderTests::KIND], true)) {
                        app(DailyReportReminderGuard::class)->authorize($message);
                    }
                    ReportMailWindow::authorizeMessage($message);
                }));
            $message->fill(['status' => 'accepted', 'provider_message_id' => $receipt, 'accepted_at' => now(), 'error_code' => null])->save();
        } catch (MailDeliveryException $e) {
            $retry = $e->outcome === 'retry' && $message->attempts < 3;
            $message->fill(['status' => $retry ? 'queued' : ($e->outcome === 'unknown' ? 'unknown' : ($e->outcome === 'cancelled' ? 'cancelled' : 'failed')), 'error_code' => $e->errorCode, 'available_at' => now()->addMinutes($message->attempts)])->save();
        } catch (ValidationException) {
            $message->fill(['status' => 'cancelled', 'error_code' => 'RECIPIENT_INACTIVE'])->save();
        } catch (Throwable) {
            // If we cannot prove that no send occurred, require manual review.
            $message->fill(['status' => 'unknown', 'error_code' => 'RESULT_REQUIRES_REVIEW'])->save();
        }
    }

    public function recoverInterrupted(): int
    {
        return MailMessage::query()->where('status', 'sending')->where('started_at', '<', now()->subMinutes(5))
            ->update(['status' => 'unknown', 'error_code' => 'PROCESS_INTERRUPTED']);
    }

    public function recipient(int $organizationId, int $userId): User
    {
        $member = OrganizationMembership::query()->where('organization_id', $organizationId)->where('user_id', $userId)->where('is_default', true)->where('is_active', true)->with('user')->first();
        if ($member === null || $member->user === null || filter_var($member->user->email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['recipient_user_id' => 'Chọn nhân viên đang hoạt động và có email hợp lệ trong KPS.']);
        }

        return $member->user;
    }

    public function allowedTestEmail(string $email): bool
    {
        return in_array(mb_strtolower($email), array_map('mb_strtolower', config('kps_mail.test_recipients', [])), true);
    }
}
