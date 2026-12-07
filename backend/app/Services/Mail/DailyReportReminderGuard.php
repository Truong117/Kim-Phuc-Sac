<?php

namespace App\Services\Mail;

use App\Models\MailMessage;

final class DailyReportReminderGuard
{
    public function authorize(MailMessage $message): void
    {
        if ($message->kind === DailyReportReminderTests::KIND) {
            app(DailyReportReminderTests::class)->authorize($message);

            return;
        }
        if ($message->kind !== DailyReportReminders::KIND) {
            return;
        }
        $reason = app(DailyReportReminders::class)->cancellationReason($message);
        if ($reason !== null) {
            throw new MailDeliveryException($reason, 'cancelled');
        }
    }
}
