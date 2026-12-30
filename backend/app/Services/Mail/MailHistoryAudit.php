<?php

namespace App\Services\Mail;

use App\Models\MailMessage;
use App\Models\PersonalWeeklyMailDelivery;
use App\Models\ReportAutomationCycle;
use App\Models\ReportAutomationDelivery;
use App\Models\User;
use App\Services\Social\Analytics\FacebookSamplingAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Read-only provenance from durable links/private server contexts, never mail text. */
final class MailHistoryAudit
{
    public function forMessages(Collection $messages, int $organizationId): array
    {
        if ($messages->isEmpty()) {
            return [];
        }
        $ids = $messages->modelKeys();
        $companyReady = Schema::hasTable('report_automation_deliveries');
        $company = $companyReady
            ? ReportAutomationDelivery::query()->whereIn('mail_message_id', $ids)->get()->keyBy('mail_message_id') : collect();
        $personal = Schema::hasTable('personal_weekly_mail_deliveries')
            ? PersonalWeeklyMailDelivery::query()->whereIn('mail_message_id', $ids)->get()->keyBy('mail_message_id') : collect();
        $cycleIds = $company->pluck('cycle_id')->merge($personal->pluck('cycle_id'))->unique();
        $cycles = $cycleIds->isNotEmpty() && Schema::hasTable('report_automation_cycles')
            ? ReportAutomationCycle::query()->where('organization_id', $organizationId)->whereIn('id', $cycleIds)
                ->get(['id', 'organization_id', 'actor_user_id', 'kind', 'end_date', 'mail_due_at'])->keyBy('id') : collect();
        $userIds = $messages->pluck('created_by')->merge($messages->pluck('recipient_user_id'))->unique();
        // Retain inactive colleagues' names, but never pull names from a foreign organization.
        $names = User::query()->whereIn('id', $userIds)
            ->whereHas('organizationMemberships', fn ($query) => $query->where('organization_id', $organizationId))
            ->pluck('name', 'id');

        return $messages->mapWithKeys(function (MailMessage $message) use ($company, $companyReady, $personal, $cycles, $names, $organizationId): array {
            $audit = [
                'source' => 'unknown', 'source_detail' => 'unknown',
                'created_by_name' => $names->get($message->created_by), 'recipient_name' => $names->get($message->recipient_user_id),
                'period' => null, 'scheduled_at' => null, 'expires_at' => null,
                'started_at' => $message->started_at?->toIso8601String(), 'updated_at' => $message->updated_at->toIso8601String(),
                'attempts' => $message->attempts,
            ];
            $delivery = $company->get($message->id) ?? $personal->get($message->id);
            if ($delivery !== null) {
                $cycle = $cycles->get($delivery->cycle_id);
                $isPersonal = $delivery instanceof PersonalWeeklyMailDelivery;
                $recipientId = $isPersonal ? $delivery->user_id : $delivery->recipient_user_id;
                if (! ($company->has($message->id) && $personal->has($message->id))
                    && $message->kind === 'internal' && $cycle !== null && in_array($cycle->kind, ['daily', 'weekly'], true)
                    && (int) $recipientId === (int) $message->recipient_user_id && (int) $cycle->actor_user_id === (int) $message->created_by
                    && (! $isPersonal || ((int) $delivery->organization_id === $organizationId && $cycle->kind === 'weekly' && $delivery->end_date->equalTo($cycle->end_date)))) {
                    $audit['source'] = 'automatic';
                    $audit['source_detail'] = $isPersonal ? 'personal_weekly_report' : 'company_report';
                    $audit['period'] = ['kind' => $cycle->kind, 'start_date' => $cycle->end_date->subDays($cycle->kind === 'weekly' ? 6 : 0)->toDateString(), 'end_date' => $cycle->end_date->toDateString()];
                    $audit['scheduled_at'] = $cycle->mail_due_at?->toIso8601String();
                    $audit['expires_at'] = ReportMailWindow::expiresAt($cycle)->toIso8601String();
                }

                // A broken/foreign association must not silently become a manual send.
                return [$message->id => $audit];
            }

            $payload = $message->payload;
            if ($message->kind === FacebookSamplingAlert::KIND && isset($payload['facebook_sampling_context']['pause_id'])) {
                $audit['source'] = 'automatic';
                $audit['source_detail'] = FacebookSamplingAlert::KIND;
            } elseif ($message->kind === 'report_reminder') {
                $context = $payload['reminder_context'] ?? [];
                $date = $context['report_date'] ?? null;
                $cutoff = $context['cutoff_at'] ?? null;
                try {
                    if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && CarbonImmutable::parse($date)->toDateString() === $date && is_string($cutoff)) {
                        $deadline = CarbonImmutable::parse($cutoff);
                        $audit['source'] = 'automatic';
                        $audit['source_detail'] = 'report_reminder';
                        $audit['period'] = ['kind' => 'daily', 'start_date' => $date, 'end_date' => $date];
                        $audit['scheduled_at'] = $deadline->subHour()->toIso8601String();
                        $audit['expires_at'] = $deadline->toIso8601String();
                    }
                } catch (\Throwable) {
                    // Invalid historic metadata is shown as unknown; history remains readable.
                }
            } elseif ($message->kind === 'test' || $message->kind === 'report_reminder_test') {
                $audit['source'] = 'manual';
                $audit['source_detail'] = $message->kind === 'test' ? 'connection_test' : 'reminder_test';
            } elseif ($message->kind === 'internal') {
                if (isset($payload['ai_cost_alert_context']['delivery_id'])) {
                    $audit['source'] = 'automatic';
                    $audit['source_detail'] = 'ai_cost_alert';
                } elseif (($payload['report_context']['purpose'] ?? null) === 'report_email_verification') {
                    $audit['source'] = 'requested';
                    $audit['source_detail'] = 'verification';
                } elseif ($companyReady && ! isset($payload['report_context']) && ! isset($payload['ai_cost_alert_context']) && ! isset($payload['reminder_context'])) {
                    $audit['source'] = 'manual';
                    $audit['source_detail'] = 'compose';
                }
            }

            return [$message->id => $audit];
        })->all();
    }
}
