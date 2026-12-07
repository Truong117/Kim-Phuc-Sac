<?php

namespace App\Services\Mail;

use App\Models\DailyReport;
use App\Models\MailMessage;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\KpsMembershipResolver;
use App\Services\ReportCalendar;
use App\Services\ReportClock;
use App\Services\ReportParticipationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Current-day only; never catch up expired reminders or invoke AI. */
final class DailyReportReminders
{
    public const KIND = 'report_reminder';

    public function __construct(
        private readonly ReportClock $clock,
        private readonly ReportCalendar $calendar,
        private readonly ReportParticipationService $participation,
        private readonly MailAccess $access,
        private readonly KpsMembershipResolver $memberships,
    ) {}

    public static function requestKey(int $organizationId, int $userId, string $date): string
    {
        // Use the existing unique (organization_id, request_key) ledger, across
        // restarts, concurrent ticks, sender/config changes and address edits.
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'kps:daily-report-reminder:'.config('app.env').":$organizationId:$userId:$date")->toString();
    }

    public function ready(): bool
    {
        foreach (['mail_messages', 'mail_connections', 'daily_reports', 'report_holidays'] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    public function inWindow(string $date): bool
    {
        $now = CarbonImmutable::now('UTC');
        $cutoff = $this->clock->cutoffForDate($date);

        return $date === $this->clock->businessDate()
            && $now->greaterThanOrEqualTo($cutoff->subHour()) && $now->lessThan($cutoff);
    }

    public function eligible(int $organizationId, int $userId, string $date): bool
    {
        $member = $this->participation->applyParticipantScope(OrganizationMembership::query())
            ->where('organization_id', $organizationId)->where('user_id', $userId)->where('is_active', true)->where('is_default', true)
            ->whereHas('organization', fn ($q) => $q->where('code', KpsMembershipResolver::ORGANIZATION_CODE)->where('is_active', true))
            ->with('user')->first();

        return $member !== null && $member->user !== null
            && $this->clock->inBusinessTimezone($member->created_at)->toDateString() <= $date
            && ReportEmailPolicy::reason($member->user->email) === null
            && $this->calendar->isReportingDate($date, $organizationId)
            && ! DailyReport::query()->where('organization_id', $organizationId)->where('user_id', $userId)->whereDate('report_date', $date)->exists();
    }

    /** Called both by the outbox and immediately before Gmail's send POST. */
    public function cancellationReason(MailMessage $message): ?string
    {
        $context = $message->payload['reminder_context'] ?? [];
        $date = $context['report_date'] ?? '';
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || ($context['environment'] ?? null) !== config('app.env')
            || $message->request_key !== self::requestKey((int) $message->organization_id, (int) $message->recipient_user_id, $date)) {
            return 'REPORT_REMINDER_CONTEXT_CHANGED';
        }
        if ($date !== $this->clock->businessDate() || ! $this->inWindow($date)) {
            return 'REPORT_REMINDER_EXPIRED';
        }
        if (! config('report_reminders.enabled') || ! config('kps_mail.enabled') || ! config('kps_mail.send_enabled')) {
            return 'REPORT_REMINDER_DISABLED';
        }
        if (($context['cutoff_at'] ?? null) !== $this->clock->cutoffForDate($date)->toIso8601String()) {
            return 'REPORT_REMINDER_CONTEXT_CHANGED';
        }
        $actor = User::query()->find((int) config('report_reminders.actor_user_id'));
        $membership = $actor === null ? null : $this->access->membership($actor);
        if ($actor === null || (int) $message->created_by !== (int) $actor->id || $membership === null
            || (int) $membership->organization_id !== (int) $message->organization_id) {
            return 'REPORT_REMINDER_ACCESS_CHANGED';
        }
        $recipient = User::query()->find($message->recipient_user_id);
        if ($recipient === null || $recipient->email !== ($message->payload['to'] ?? null)
            || ! $this->eligible((int) $message->organization_id, (int) $message->recipient_user_id, $date)) {
            return 'REPORT_REMINDER_NO_LONGER_NEEDED';
        }

        // Eligibility queries can take time on a waking free server.
        return $this->inWindow($date) ? null : 'REPORT_REMINDER_EXPIRED';
    }

    public function tick(): array
    {
        $counts = ['status' => 'disabled', 'queued' => 0, 'processed' => 0, 'cancelled' => 0, 'errors' => 0];
        if (! config('report_reminders.enabled')) {
            return $counts;
        }
        if (! $this->ready()) {
            return [...$counts, 'status' => 'migration_required'];
        }
        // Only this feature's interrupted sends are ambiguous. Never resend them.
        MailMessage::query()->where('kind', self::KIND)->where('status', 'sending')->where('started_at', '<', now()->subMinutes(5))
            ->update(['status' => 'unknown', 'error_code' => 'PROCESS_INTERRUPTED']);
        foreach (MailMessage::query()->where('kind', self::KIND)->where('status', 'queued')->oldest()->limit(100)->get() as $message) {
            $reason = $this->cancellationReason($message);
            if ($reason !== null) {
                $counts['cancelled'] += MailMessage::query()->whereKey($message->id)->where('status', 'queued')
                    ->update(['status' => 'cancelled', 'error_code' => $reason]);
            }
        }
        $date = $this->clock->businessDate();
        if (! $this->inWindow($date)) {
            return [...$counts, 'status' => 'outside_window'];
        }
        if (! config('kps_mail.enabled') || ! config('kps_mail.send_enabled') || ! app(MailConfiguration::class)->ready()) {
            return [...$counts, 'status' => 'mail_not_ready'];
        }
        $actor = User::query()->findOrFail((int) config('report_reminders.actor_user_id'));
        $org = (int) $this->access->require($actor)->organization_id;
        abort_unless((int) $this->memberships->activeOrganizationOrFail()->id === $org, 403);
        if (! $this->calendar->isReportingDate($date, $org)) {
            return [...$counts, 'status' => 'non_reporting_day'];
        }
        $limit = max(1, min(50, (int) config('report_reminders.max_messages_per_tick', 20)));
        $members = $this->participation->applyParticipantScope(OrganizationMembership::query())
            ->where('organization_id', $org)->where('is_active', true)->where('is_default', true)->lazyById(100);
        foreach ($members as $member) {
            if ($counts['processed'] >= $limit || $counts['errors'] >= $limit || ! $this->inWindow($date)) {
                break;
            }
            try {
                $message = $this->queue($actor, (int) $member->user_id, $date);
                if ($message === null || $message->status !== 'queued' || $message->available_at->isFuture()) {
                    continue;
                }
                $counts['queued'] += (int) $message->wasRecentlyCreated;
                app(MailOutbox::class)->process($message->id);
                $counts['processed']++;
            } catch (Throwable) {
                // Do not print email addresses, report contents or provider credentials.
                $counts['errors']++;
            }
        }

        return [...$counts, 'status' => 'ok'];
    }

    /** Queueing is separately testable; it performs no provider call. */
    public function queue(User $actor, int $recipientId, string $date): ?MailMessage
    {
        abort_unless(config('report_reminders.enabled') && (int) config('report_reminders.actor_user_id') === (int) $actor->id, 403);
        $org = (int) $this->access->require($actor)->organization_id;

        return DB::transaction(function () use ($actor, $recipientId, $date, $org): ?MailMessage {
            Organization::query()->whereKey($org)->lockForUpdate()->firstOrFail();
            $key = self::requestKey($org, $recipientId, $date);
            $existing = MailMessage::query()->where('organization_id', $org)->where('request_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }
            if (! $this->inWindow($date) || ! $this->eligible($org, $recipientId, $date)) {
                return null;
            }
            $cutoff = $this->clock->cutoffForDate($date);
            $origin = rtrim((string) config('kps_mail.frontend_url'), '/');
            abort_unless(filter_var($origin, FILTER_VALIDATE_URL) && parse_url($origin, PHP_URL_SCHEME) === 'https'
                && ! parse_url($origin, PHP_URL_USER) && ! parse_url($origin, PHP_URL_QUERY) && ! parse_url($origin, PHP_URL_FRAGMENT), 409, 'REPORT_REMINDER_FRONTEND_URL_REQUIRED');
            $displayDate = $this->clock->inBusinessTimezone($cutoff)->format('d/m/Y');
            $time = $this->clock->inBusinessTimezone($cutoff)->format('H:i');
            $body = implode("\n\n", ['Chào anh/chị,', 'NHẮC BÁO CÁO NGÀY '.$displayDate,
                'Hệ thống chưa ghi nhận báo cáo công việc của anh/chị ngày '.$displayDate.'.',
                'Vui lòng lưu báo cáo trước '.$time.' ngày '.$displayDate.' (múi giờ '.config('reports.timezone').'). Bản nháp trên thiết bị chưa được tính là đã báo cáo.',
                'Mở báo cáo hôm nay: '.$origin.'/reports/new',
                'Nếu anh/chị vừa lưu báo cáo, vui lòng bỏ qua thư này. Thư chỉ nhắc việc nộp báo cáo, không yêu cầu tất cả công việc phải hoàn thành.',
                app(MailConfiguration::class)->fromName()]);

            return app(MailOutbox::class)->queueDailyReportReminder($actor, $recipientId, $key, '[KPS] Nhắc báo cáo ngày '.$displayDate.' trước '.$time, $body,
                ['environment' => config('app.env'), 'report_date' => $date, 'cutoff_at' => $cutoff->toIso8601String()]);
        });
    }
}
