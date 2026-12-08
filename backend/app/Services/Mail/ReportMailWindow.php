<?php

namespace App\Services\Mail;

use App\Models\MailMessage;
use App\Models\PersonalWeeklyMailDelivery;
use App\Models\ReportAutomationCycle;
use App\Models\ReportAutomationDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/** Calendar deadlines belong to the report period, never to queue/retry times. */
final class ReportMailWindow
{
    public const EXPIRED = 'REPORT_AUTOMATION_MAIL_EXPIRED';

    public static function expiresAt(ReportAutomationCycle $cycle): CarbonImmutable
    {
        $end = CarbonImmutable::parse($cycle->end_date->toDateString(), config('reports.timezone', 'Asia/Ho_Chi_Minh'))->startOfDay();

        // KPS weeks run Sunday-Saturday. Weekly mail expires when the next
        // reporting week ends; daily mail expires at the end of the next day.
        return $end->addDays(match ($cycle->kind) {
            'daily' => 2,
            'weekly' => 8,
            default => 0, // An unsupported historic kind cannot extend a window.
        })->utc();
    }

    public static function expired(ReportAutomationCycle $cycle): bool
    {
        $deadline = self::expiresAt($cycle);

        return now()->greaterThanOrEqualTo($deadline);
    }

    /** Follow durable automatic-delivery links; manual subjects are not a policy signal. */
    public static function expiredMessage(MailMessage $message): bool
    {
        if ($message->kind !== 'internal') {
            return false;
        }
        foreach ([ReportAutomationDelivery::class, PersonalWeeklyMailDelivery::class] as $model) {
            if (! Schema::hasTable((new $model)->getTable())) {
                continue;
            }
            $delivery = $model::query()->where('mail_message_id', $message->id)->first();
            if ($delivery !== null) {
                $cycle = ReportAutomationCycle::query()->find($delivery->cycle_id);
                if ($cycle !== null) {
                    // End with the clock check, not another DB round trip that
                    // could itself cross midnight before the provider POST.
                    return self::expired($cycle);
                }
            }
        }

        return false;
    }

    /** Called again after token refresh, immediately before the provider send POST. */
    public static function authorizeMessage(MailMessage $message): void
    {
        if (self::expiredMessage($message)) {
            throw new MailDeliveryException(self::EXPIRED, 'cancelled');
        }
    }

    public static function expireCompany(ReportAutomationCycle $cycle): void
    {
        self::expireDeliveries(ReportAutomationDelivery::query()->where('cycle_id', $cycle->id), ['pending']);
        // Accepted and ambiguous outcomes remain historical facts, not unsent mail.
        if (! in_array($cycle->mail_status, ['accepted', 'attention'], true)) {
            $cycle->update(['mail_status' => 'expired', 'error_code' => self::EXPIRED]);
        }
    }

    public static function expirePersonal(ReportAutomationCycle $cycle): void
    {
        self::expireDeliveries(PersonalWeeklyMailDelivery::query()->where('cycle_id', $cycle->id), ['waiting_analysis', 'waiting_mail']);
        $cycle->update(['personal_mail_finished_at' => now()]);
    }

    private static function expireDeliveries(Builder $query, array $waiting): void
    {
        (clone $query)->whereNull('mail_message_id')->whereIn('status', $waiting)
            ->update(['status' => 'skipped', 'error_code' => self::EXPIRED]);
        MailMessage::query()->whereIn('id', (clone $query)->whereNotNull('mail_message_id')->select('mail_message_id'))
            ->where('status', 'queued')->update(['status' => 'cancelled', 'error_code' => self::EXPIRED]);
        (clone $query)->whereNotIn('status', ['accepted', 'unknown'])->whereIn('mail_message_id',
            MailMessage::query()->where('status', 'cancelled')->where('error_code', self::EXPIRED)->select('id'))
            ->update(['status' => 'cancelled', 'error_code' => self::EXPIRED]);
    }
}
