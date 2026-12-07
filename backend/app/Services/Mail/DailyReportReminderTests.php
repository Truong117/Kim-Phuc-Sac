<?php

namespace App\Services\Mail;

use App\Models\MailMessage;
use App\Models\Organization;
use App\Models\User;
use App\Services\ReportClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** A separate manual-only purpose; never consumes the automatic daily reminder key. */
final class DailyReportReminderTests
{
    public const KIND = 'report_reminder_test';

    public function preview(): array
    {
        $mail = app(DailyReportReminderMail::class)->build(app(ReportClock::class)->businessDate(), true);

        return [...$mail, 'fingerprint' => hash('sha256', json_encode($mail, JSON_THROW_ON_ERROR))];
    }

    public function send(User $actor, int $recipientId, string $requestKey, string $fingerprint): MailMessage
    {
        $org = (int) app(MailAccess::class)->require($actor)->organization_id;
        $message = DB::transaction(function () use ($actor, $recipientId, $requestKey, $fingerprint, $org): MailMessage {
            Organization::query()->whereKey($org)->lockForUpdate()->firstOrFail();
            $existing = MailMessage::query()->where('organization_id', $org)->where('request_key', $requestKey)->first();
            if ($existing !== null) {
                abort_unless($existing->kind === self::KIND && (int) $existing->created_by === (int) $actor->id
                    && (int) $existing->recipient_user_id === $recipientId, 409);

                return $existing;
            }
            // A durable, cross-instance cooldown. Replaying an existing key is still safe.
            abort_if(MailMessage::query()->where('organization_id', $org)->where('created_by', $actor->id)->where('kind', self::KIND)
                ->where('created_at', '>', now()->subMinute())->exists(), 429, 'REPORT_REMINDER_TEST_COOLDOWN');
            $outbox = app(MailOutbox::class);
            $recipient = $outbox->recipient($org, $recipientId);
            if (ReportEmailPolicy::reason($recipient->email) !== null) {
                throw ValidationException::withMessages(['recipient_user_id' => 'Chọn tài khoản KPS đang hoạt động có email thật hợp lệ.']);
            }
            $mail = $this->preview();
            if (! hash_equals($mail['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['preview_fingerprint' => 'Nội dung đã thay đổi. Tải lại bản xem trước rồi gửi thử.']);
            }

            return $outbox->queueDailyReportReminderTest($actor, $recipientId, $requestKey, $mail['subject'], $mail['body'],
                ['environment' => config('app.env'), 'expires_at' => CarbonImmutable::now('UTC')->addMinutes(10)->toIso8601String()]);
        });
        // One bounded send in this HTTP request, compatible with a sleeping free host.
        app(MailOutbox::class)->process($message->id);

        return $message->fresh();
    }

    public function authorize(MailMessage $message): void
    {
        $context = $message->payload['reminder_context'] ?? [];
        try {
            $expires = CarbonImmutable::parse($context['expires_at'] ?? 'invalid');
        } catch (Throwable) {
            throw new MailDeliveryException('REPORT_REMINDER_CONTEXT_CHANGED', 'cancelled');
        }
        if (($context['environment'] ?? null) !== config('app.env') || $expires->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            throw new MailDeliveryException('REPORT_REMINDER_TEST_EXPIRED', 'cancelled');
        }
        $actor = User::query()->find($message->created_by);
        $member = $actor === null ? null : app(MailAccess::class)->membership($actor);
        if ($member === null || (int) $member->organization_id !== (int) $message->organization_id) {
            throw new MailDeliveryException('REPORT_REMINDER_ACCESS_CHANGED', 'cancelled');
        }
        $recipient = app(MailOutbox::class)->recipient((int) $message->organization_id, (int) $message->recipient_user_id);
        if ($recipient->email !== ($message->payload['to'] ?? null) || ReportEmailPolicy::reason($recipient->email) !== null) {
            throw new MailDeliveryException('REPORT_REMINDER_NO_LONGER_NEEDED', 'cancelled');
        }
        // No current-time window, holiday or report-presence bypass in the automatic guard.
        // Only this separate test kind is explicitly permitted at any hour.
        if ($expires->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            throw new MailDeliveryException('REPORT_REMINDER_TEST_EXPIRED', 'cancelled');
        }
    }
}
