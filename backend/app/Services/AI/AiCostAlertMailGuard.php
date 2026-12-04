<?php

namespace App\Services\AI;

use App\Models\AiCostAlert;
use App\Models\AiCostAlertSetting;
use App\Models\MailMessage;
use App\Models\User;
use App\Services\Mail\MailDeliveryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AiCostAlertMailGuard
{
    public function canProcess(MailMessage $message): bool
    {
        $context = $message->payload['ai_cost_alert_context'] ?? null;
        if ($context === null) {
            return true;
        }
        try {
            abort_unless(app(AiCostAlerts::class)->ready(), 403);
            $delivery = DB::table('ai_cost_alert_deliveries')->where('id', $context['delivery_id'] ?? 0)->first();
            abort_unless($delivery && $delivery->mail_message_id === $message->id
                && (int) $delivery->recipient_user_id === (int) $message->recipient_user_id, 403);
            $event = AiCostAlert::query()->findOrFail($delivery->alert_id);
            $setting = AiCostAlertSetting::query()->where('organization_id', $event->organization_id)->where('environment', config('app.env'))->firstOrFail();
            abort_unless($event->environment === config('app.env') && (int) $event->organization_id === (int) $message->organization_id, 403);
            if (! $setting->enabled) {
                return false;
            }
            abort_if($setting->enabled_at?->greaterThan($event->created_at), 403);
            $actor = User::query()->findOrFail($message->created_by);
            $access = app(AiCostAlertAccess::class);
            abort_unless($access->organization($actor) === (int) $message->organization_id
                && $access->recipient((int) $message->organization_id, (int) $message->recipient_user_id), 403);
        } catch (Throwable) {
            throw new MailDeliveryException('AI_COST_ALERT_ACCESS_REVOKED');
        }

        return true;
    }
}
