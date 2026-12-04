<?php

namespace App\Services\AI;

use App\Models\AiBudgetPeriod;
use App\Models\AiCostAlert;
use App\Models\AiCostAlertSetting;
use App\Models\AiCostBalanceCheckpoint;
use App\Models\MailMessage;
use App\Models\Organization;
use App\Models\User;
use App\Services\Mail\MailOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AiCostAlerts
{
    public function ready(): bool
    {
        foreach (['ai_cost_charge_entries', 'ai_cost_alert_settings', 'ai_cost_balance_checkpoints', 'ai_cost_alerts', 'ai_cost_alert_deliveries'] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    private function settings(int $org)
    {
        return AiCostAlertSetting::query()->where('organization_id', $org)->where('environment', config('app.env'));
    }

    public function read(User $viewer): array
    {
        $org = app(AiCostAlertAccess::class)->organization($viewer);
        $ready = $this->ready();
        $setting = $ready ? $this->settings($org)->first() : null;
        $recipients = app(AiCostAlertAccess::class)->recipients($org);
        $history = $ready ? AiCostAlert::query()->where('organization_id', $org)->where('environment', config('app.env'))->latest('id')->limit(15)->get() : collect();

        return ['schema_ready' => $ready, 'scheduler_mode' => config('ai_cost_alerts.scheduler_mode'),
            'settings' => ['enabled' => $setting?->enabled ?? false,
                'spike_min_usd' => $this->dollars($setting?->spike_min_microusd ?? 1000000), 'spike_multiplier' => (int) ($setting?->spike_multiplier ?? 3),
                'low_balance_usd' => $this->dollars($setting?->low_balance_microusd ?? 5000000), 'critical_balance_usd' => $this->dollars($setting?->critical_balance_microusd ?? 2000000)],
            'last_checked_at' => $setting?->last_checked_at?->toISOString(), 'last_error' => $setting?->last_error,
            'recipients' => array_map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email], $recipients),
            'balance' => $ready ? $this->balance($org) : null,
            'checkpoints' => $ready ? AiCostBalanceCheckpoint::query()->where('organization_id', $org)->where('environment', config('app.env'))->latest('id')->limit(10)->get()
                ->map(fn ($p) => ['id' => $p->id, 'balance_microusd' => (int) $p->balance_microusd, 'recorded_at' => $p->recorded_at->toISOString(), 'note' => $p->note])->all() : [],
            'alerts' => $history->map(function ($a): array {
                $deliveries = DB::table('ai_cost_alert_deliveries as d')->leftJoin('mail_messages as m', 'm.id', '=', 'd.mail_message_id')->where('d.alert_id', $a->id)
                    ->select('d.status', 'm.status as mail_status', 'd.error_code', 'm.error_code as mail_error')->get();

                return ['id' => $a->id, 'kind' => $a->kind, 'subject' => $a->snapshot['mail']['subject'], 'created_at' => $a->created_at->toISOString(),
                    'recipients' => $deliveries->count(), 'accepted' => $deliveries->filter(fn ($d) => ($d->mail_status ?? $d->status) === 'accepted')->count(),
                    'attention' => $deliveries->filter(fn ($d) => $d->error_code !== null || $d->mail_error !== null || in_array($d->mail_status ?? $d->status, ['unknown', 'failed', 'cancelled'], true))->count()];
            })->all()];
    }

    private function dollars(int $amount): string
    {
        return number_format($amount / 1000000, 6, '.', '');
    }

    public function save(User $actor, array $data): void
    {
        $org = app(AiCostAlertAccess::class)->organization($actor);
        abort_unless($this->ready(), 503, 'AI_COST_ALERT_MIGRATION_REQUIRED');
        DB::transaction(function () use ($org, $actor, $data): void {
            Organization::query()->whereKey($org)->lockForUpdate()->firstOrFail();
            $setting = $this->settings($org)->first();
            $enabledAt = $data['enabled'] && ! $setting?->enabled ? now() : $setting?->enabled_at;
            $this->settings($org)->updateOrCreate(['organization_id' => $org, 'environment' => config('app.env')], [
                'actor_user_id' => $actor->id, 'enabled' => $data['enabled'], 'enabled_at' => $enabledAt,
                'spike_min_microusd' => AiCostLedger::microusd($data['spike_min_usd']), 'spike_multiplier' => $data['spike_multiplier'],
                'low_balance_microusd' => AiCostLedger::microusd($data['low_balance_usd']),
                'critical_balance_microusd' => AiCostLedger::microusd($data['critical_balance_usd']), 'last_error' => null,
            ]);
        });
    }

    public function checkpoint(User $actor, array $data): void
    {
        $org = app(AiCostAlertAccess::class)->organization($actor);
        abort_unless($this->ready(), 503, 'AI_COST_ALERT_MIGRATION_REQUIRED');
        DB::transaction(function () use ($org, $actor, $data): void {
            Organization::query()->whereKey($org)->lockForUpdate()->firstOrFail();
            $amount = AiCostLedger::microusd($data['balance_usd']);
            $existing = AiCostBalanceCheckpoint::query()->where('organization_id', $org)->where('environment', config('app.env'))->where('request_key', strtolower($data['request_key']))->first();
            if ($existing !== null) {
                abort_unless((int) $existing->created_by === (int) $actor->id && (int) $existing->balance_microusd === $amount && $existing->note === ($data['note'] ?? null), 409, 'AI_BALANCE_REQUEST_CHANGED');

                return;
            }
            // Serialize with all in-flight gateway settlements. A repeated browser
            // request replays the SAME checkpoint instead of erasing later spend.
            AiBudgetPeriod::query()->firstOrCreate(['environment' => config('app.env'), 'provider' => 'openai', 'billing_period' => now('UTC')->format('Y-m')],
                ['reserved_cost_microusd' => 0, 'spent_cost_microusd' => 0]);
            AiBudgetPeriod::query()->where('environment', config('app.env'))->where('provider', 'openai')->orderBy('id')->lockForUpdate()->get();
            AiCostBalanceCheckpoint::query()->create(['organization_id' => $org, 'environment' => config('app.env'), 'created_by' => $actor->id,
                'request_key' => strtolower($data['request_key']), 'balance_microusd' => $amount, 'ledger_total_microusd' => AiCostLedger::total($org),
                'last_ledger_id' => (int) (AiCostLedger::entries($org)->max('id') ?? 0), 'note' => $data['note'] ?? null, 'recorded_at' => now('UTC')]);
        });
    }

    public function balance(int $org): ?array
    {
        $point = AiCostBalanceCheckpoint::query()->where('organization_id', $org)->where('environment', config('app.env'))->latest('id')->first();
        if ($point === null) {
            return null;
        }
        $spent = AiCostLedger::total($org) - (int) $point->ledger_total_microusd;
        abort_if($spent < 0, 409, 'AI_COST_LEDGER_REQUIRES_REVIEW');
        $reserved = AiCostLedger::reservations($org);
        $remaining = (int) $point->balance_microusd - $spent;

        return ['checkpoint_id' => $point->id, 'checkpoint_microusd' => (int) $point->balance_microusd, 'spent_since_microusd' => $spent,
            'uncertain_microusd' => (int) AiCostLedger::entries($org)->where('id', '>', $point->last_ledger_id)->where('measured', false)->sum('cost_microusd'),
            'remaining_microusd' => $remaining, 'reserved_microusd' => $reserved, 'available_microusd' => $remaining - $reserved,
            'recorded_at' => $point->recorded_at->toISOString(), 'recorded_at_local' => $point->recorded_at->setTimezone(AiCostSummary::TIMEZONE)->format('H:i d/m/Y'),
            'stale' => $point->recorded_at->lessThan(now()->subDays(7))];
    }

    public function tick(): array
    {
        if (! $this->ready()) {
            return ['status' => 'migration_required', 'checked' => 0];
        }
        $settings = AiCostAlertSetting::query()->where('environment', config('app.env'))->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes(5)))->orderBy('last_checked_at')->limit(20)->get();
        foreach ($settings as $candidate) {
            try {
                DB::transaction(function () use ($candidate): void {
                    Organization::query()->whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
                    $setting = $this->settings((int) $candidate->organization_id)->lockForUpdate()->firstOrFail();
                    if (! $setting->enabled || $setting->last_checked_at?->greaterThan(now()->subMinutes(5))) {
                        return;
                    }
                    $actor = User::query()->findOrFail($setting->actor_user_id);
                    abort_unless(app(AiCostAlertAccess::class)->organization($actor) === (int) $setting->organization_id, 403);
                    $org = (int) $setting->organization_id;
                    $metrics = [...AiCostLedger::recent($org), 'balance' => $this->balance($org),
                        'balance_warning_microusd' => (int) $setting->low_balance_microusd, 'balance_critical_microusd' => (int) $setting->critical_balance_microusd];
                    $metrics['trigger_microusd'] = max((int) $setting->spike_min_microusd, $metrics['baseline_active_days'] >= 3 ? $metrics['baseline_microusd'] * $setting->spike_multiplier : 0);
                    $recipients = app(AiCostAlertAccess::class)->recipients($org);
                    $setting->update(['last_checked_at' => now(), 'last_error' => $recipients === [] ? 'AI_COST_ALERT_NO_RECIPIENTS' : null]);
                    if ($recipients === []) {
                        return;
                    }
                    if ($metrics['today_microusd'] >= $metrics['trigger_microusd']) {
                        $day = AiCostAlert::query()->where('organization_id', $org)->where('environment', config('app.env'))->where('kind', 'spike')
                            ->where('created_at', '>=', CarbonImmutable::parse($metrics['date'], AiCostSummary::TIMEZONE)->utc())->orderBy('id')->get();
                        $last = $day->last();
                        if ($day->count() < 3 && ($last === null || ($last->created_at->lessThanOrEqualTo(now()->subHour())
                            && $metrics['today_microusd'] >= 2 * $last->snapshot['metrics']['today_microusd']))) {
                            $this->event($org, 'spike', 'spike:'.$metrics['date'].':'.($day->count() + 1), $metrics, $recipients);
                        }
                    }
                    $balance = $metrics['balance'];
                    if ($balance !== null && $balance['available_microusd'] <= $setting->low_balance_microusd) {
                        $kind = $balance['available_microusd'] <= $setting->critical_balance_microusd ? 'balance_critical' : 'balance_low';
                        // One notification per level/checkpoint, and no downgraded
                        // warning after a critical notification for that same point.
                        $criticalKey = hash('sha256', 'balance_critical:'.$balance['checkpoint_id']);
                        $critical = AiCostAlert::query()->where('organization_id', $org)->where('environment', config('app.env'))->where('event_key', $criticalKey)->exists();
                        if ($kind === 'balance_critical' || ! $critical) {
                            $this->event($org, $kind, $kind.':'.$balance['checkpoint_id'], $metrics, $recipients);
                        }
                    }
                });
            } catch (Throwable) {
                $candidate->update(['last_checked_at' => now(), 'last_error' => 'AI_COST_ALERT_REQUIRES_REVIEW']);
            }
        }
        $this->deliver();

        return ['status' => 'ok', 'checked' => $settings->count()];
    }

    private function event(int $org, string $kind, string $key, array $metrics, array $recipients): void
    {
        $event = AiCostAlert::query()->firstOrCreate(['organization_id' => $org, 'environment' => config('app.env'), 'event_key' => hash('sha256', $key)],
            ['kind' => $kind, 'snapshot' => ['metrics' => $metrics, 'mail' => app(AiCostAlertMail::class)->build($kind, $metrics)]]);
        if (! $event->wasRecentlyCreated) {
            return;
        }
        foreach ($recipients as $user) {
            DB::table('ai_cost_alert_deliveries')->insert(['alert_id' => $event->id, 'recipient_user_id' => $user->id, 'request_key' => (string) Str::uuid(),
                'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function superseded(AiCostAlert $event, AiCostAlertSetting $setting): bool
    {
        if ($setting->enabled_at?->greaterThan($event->created_at)) {
            return true;
        }
        if (in_array($event->kind, ['balance_low', 'balance_critical'], true)) {
            $latest = AiCostBalanceCheckpoint::query()->where('organization_id', $event->organization_id)
                ->where('environment', $event->environment)->max('id');

            return (int) $latest !== (int) ($event->snapshot['metrics']['balance']['checkpoint_id'] ?? 0);
        }

        return false;
    }

    private function deliver(): void
    {
        $outbox = app(MailOutbox::class);
        // Recover only this feature's outbox; other mail flows keep their own lifecycle.
        $alertMailIds = DB::table('ai_cost_alert_deliveries as d')->join('ai_cost_alerts as a', 'a.id', '=', 'd.alert_id')
            ->where('a.environment', config('app.env'))->whereNotNull('d.mail_message_id')->select('d.mail_message_id');
        MailMessage::query()->whereIn('id', $alertMailIds)->where('status', 'sending')->where('started_at', '<', now()->subMinutes(5))
            ->update(['status' => 'unknown', 'error_code' => 'PROCESS_INTERRUPTED']);
        $deliveries = DB::table('ai_cost_alert_deliveries as d')->join('ai_cost_alerts as a', 'a.id', '=', 'd.alert_id')
            ->join('ai_cost_alert_settings as s', fn ($join) => $join->on('s.organization_id', '=', 'a.organization_id')->on('s.environment', '=', 'a.environment'))
            ->where('a.environment', config('app.env'))->where('s.enabled', true)->whereIn('d.status', ['waiting', 'queued', 'sending'])->orderBy('d.updated_at')->limit(10)->select('d.*')->get();
        foreach ($deliveries as $delivery) {
            try {
                $event = AiCostAlert::query()->findOrFail($delivery->alert_id);
                $setting = $this->settings((int) $event->organization_id)->firstOrFail();
                $actor = User::query()->findOrFail($setting->actor_user_id);
                abort_unless(app(AiCostAlertAccess::class)->organization($actor) === (int) $event->organization_id
                    && app(AiCostAlertAccess::class)->recipient((int) $event->organization_id, (int) $delivery->recipient_user_id), 403);
                if ($this->superseded($event, $setting)) {
                    if ($delivery->mail_message_id !== null) {
                        MailMessage::query()->whereKey($delivery->mail_message_id)->where('status', 'queued')
                            ->update(['status' => 'cancelled', 'error_code' => 'AI_COST_ALERT_SUPERSEDED']);
                    }
                    DB::table('ai_cost_alert_deliveries')->where('id', $delivery->id)->update(['status' => 'cancelled', 'error_code' => 'AI_COST_ALERT_SUPERSEDED', 'updated_at' => now()]);

                    continue;
                }
                if ($delivery->mail_message_id === null) {
                    $mail = $event->snapshot['mail'];
                    $message = DB::transaction(function () use ($delivery, $actor, $mail, $outbox, $event) {
                        Organization::query()->whereKey($event->organization_id)->lockForUpdate()->firstOrFail();
                        $locked = DB::table('ai_cost_alert_deliveries')->where('id', $delivery->id)->lockForUpdate()->first();
                        if ($locked->mail_message_id !== null) {
                            return MailMessage::query()->findOrFail($locked->mail_message_id);
                        }
                        $message = $outbox->queueAiCostAlert($actor, (int) $locked->recipient_user_id, $locked->request_key, $mail['subject'], $mail['body'], (int) $locked->id);
                        DB::table('ai_cost_alert_deliveries')->where('id', $locked->id)->update(['mail_message_id' => $message->id, 'status' => 'queued', 'error_code' => null, 'updated_at' => now()]);

                        return $message;
                    });
                } else {
                    $message = MailMessage::query()->findOrFail($delivery->mail_message_id);
                }
                $outbox->process($message->id);
                $message->refresh();
                DB::table('ai_cost_alert_deliveries')->where('id', $delivery->id)->update(['status' => $message->status, 'error_code' => $message->error_code, 'updated_at' => now()]);
            } catch (Throwable $e) {
                $revoked = $e instanceof HttpExceptionInterface && $e->getStatusCode() === 403;
                DB::table('ai_cost_alert_deliveries')->where('id', $delivery->id)->update([
                    ...($revoked ? ['status' => 'cancelled'] : []),
                    'error_code' => $revoked ? 'AI_COST_ALERT_ACCESS_REVOKED' : 'AI_COST_ALERT_MAIL_NOT_READY', 'updated_at' => now()]);
            }
        }
    }
}
