<?php

namespace App\Services\AI;

use App\Models\AiBudgetPeriod;
use App\Models\AiUsageRecord;
use App\Services\Assistant\AssistantAiBudget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Append-only estimated charges, not a copy of the provider's cash balance. */
final class AiCostLedger
{
    // One OpenAI wallet, two independent reservation ceilings.
    public static function openAiPools(): array
    {
        return app()->environment('staging', 'testing') ? ['openai', AssistantAiBudget::POOL] : ['openai'];
    }

    public static function record(AiUsageRecord $record, AiBudgetPeriod $period, int $providerAttempts = 1): void
    {
        if ($record->provider !== 'openai' || ! Schema::hasTable('ai_cost_charge_entries')) {
            return;
        }
        // Called inside the gateway's existing period/usage lock transaction.
        // Cached responses and domain rejections never add another charge.
        DB::table('ai_cost_charge_entries')->insertOrIgnore([
            'organization_id' => $record->organization_id, 'ai_usage_record_id' => $record->id,
            'environment' => $period->environment, 'reservation_version' => $record->reservation_version,
            'feature' => $record->feature, 'model' => $record->model,
            'cost_microusd' => $record->estimated_cost_microusd,
            'measured' => $record->input_tokens !== null && $record->output_tokens !== null && $providerAttempts === 1,
            'occurred_at' => now('UTC'),
        ]);
    }

    public static function entries(int $organization)
    {
        return DB::table('ai_cost_charge_entries')->where('organization_id', $organization)->where('environment', config('app.env'));
    }

    public static function total(int $organization): int
    {
        return (int) self::entries($organization)->sum('cost_microusd');
    }

    public static function reservations(int $organization): int
    {
        return (int) DB::table('ai_usage_records as u')->join('ai_budget_periods as p', 'p.id', '=', 'u.ai_budget_period_id')
            ->where('u.organization_id', $organization)->where('p.environment', config('app.env'))->whereIn('p.provider', self::openAiPools())
            ->where('u.provider', 'openai')->where('u.status', 'running')->sum('u.reserved_cost_microusd');
    }

    public static function recent(int $organization): array
    {
        $today = CarbonImmutable::now(AiCostSummary::TIMEZONE)->startOfDay();
        $days = [];
        for ($i = 7; $i >= 0; $i--) {
            $days[$today->subDays($i)->toDateString()] = 0;
        }
        $uncertainToday = 0;
        $start = $today->subDays(7)->utc();
        foreach (self::entries($organization)->where('occurred_at', '>=', $start)->where('occurred_at', '<', $today->addDay()->utc())->lazyById(500) as $row) {
            $day = CarbonImmutable::parse($row->occurred_at, 'UTC')->setTimezone(AiCostSummary::TIMEZONE)->toDateString();
            $days[$day] += (int) $row->cost_microusd;
            if ($day === $today->toDateString() && ! $row->measured) {
                $uncertainToday += (int) $row->cost_microusd;
            }
        }
        // Historical requests predate this ledger. Use only their last recorded
        // estimate for the baseline; never fabricate their overwritten attempts.
        $legacy = DB::table('ai_usage_records as u')->join('ai_budget_periods as p', 'p.id', '=', 'u.ai_budget_period_id')
            ->where('u.organization_id', $organization)->where('p.environment', config('app.env'))->where('u.provider', 'openai')->where('p.provider', 'openai')
            ->where('u.status', '!=', 'running')->where('u.started_at', '>=', $start)->where('u.started_at', '<', $today->addDay()->utc())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ai_cost_charge_entries as c')->whereColumn('c.ai_usage_record_id', 'u.id'))
            ->select('u.id', 'u.started_at', 'u.estimated_cost_microusd', 'u.input_tokens', 'u.output_tokens', 'u.attempts');
        foreach ($legacy->lazyById(500, 'u.id', 'id') as $row) {
            $day = CarbonImmutable::parse($row->started_at, 'UTC')->setTimezone(AiCostSummary::TIMEZONE)->toDateString();
            $days[$day] += (int) $row->estimated_cost_microusd;
            if ($day === $today->toDateString() && ($row->input_tokens === null || $row->output_tokens === null || $row->attempts > 1)) {
                $uncertainToday += (int) $row->estimated_cost_microusd;
            }
        }
        $current = array_pop($days);
        $activeDays = count(array_filter($days, fn ($cost) => $cost > 0));

        return ['date' => $today->toDateString(), 'today_microusd' => $current, 'uncertain_today_microusd' => $uncertainToday, 'reserved_microusd' => self::reservations($organization),
            'baseline_microusd' => (int) round(array_sum($days) / 7), 'baseline_active_days' => $activeDays];
    }

    public static function microusd(string $amount): int
    {
        $sign = str_starts_with($amount, '-') ? -1 : 1;
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');

        return $sign * (((int) $whole * 1000000) + (int) str_pad($fraction, 6, '0'));
    }
}
