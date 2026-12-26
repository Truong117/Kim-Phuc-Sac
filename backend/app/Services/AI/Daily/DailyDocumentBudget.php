<?php

namespace App\Services\AI\Daily;

use App\Models\AiBudgetPeriod;
use App\Models\DailyReportAiDocument;
use App\Models\DailyReportAiUnit;

final class DailyDocumentBudget
{
    public const BLOCKED = 'AI_BUDGET_EXCEEDED';

    public static function monthlyCap(): float
    {
        $caps = array_filter([(float) config('kps_ai.monthly_budget_usd'), (float) config('work_report_ai.gateway.monthly_budget_usd')], fn ($cap) => $cap > 0);

        return $caps === [] ? 0 : min((float) config('daily_report_ai.gateway.monthly_budget_usd'), ...$caps);
    }

    // Read-only preflight. Only OpenAiGateway may reserve against this shared pool.
    public static function headroom(): int
    {
        $period = AiBudgetPeriod::query()->where('environment', config('app.env'))->where('provider', 'openai')
            ->where('billing_period', now('UTC')->format('Y-m'))->first();

        return max(0, (int) round(self::monthlyCap() * 1_000_000)
            - (int) $period?->spent_cost_microusd - (int) $period?->reserved_cost_microusd);
    }

    public static function blocked(DailyReportAiUnit $unit, int $limit): bool
    {
        $limit = min($limit, (int) config('daily_report_ai.max_attempts'), 2);

        return $unit->status === 'failed' && $unit->error_code === self::BLOCKED
            && $unit->result === null && $unit->attempts > 0 && $unit->attempts <= $limit;
    }

    /** Maximum cost of just the blocked parts. Zero means this revision is ineligible. */
    public static function recoveryCost(DailyReportAiDocument $document, string $sourceHash): int
    {
        if (! in_array($document->status, ['failed', 'partial'], true) || $document->source_hash !== $sourceHash
            || $document->units->whereIn('status', ['pending', 'running'])->isNotEmpty()) {
            return 0;
        }
        $config = $document->analysis_config;
        if ($config['driver'] !== 'openai' || ($config['gateway']['model'] ?? null) !== 'gpt-6-luna') {
            return 0;
        }
        $blocked = $document->units->filter(fn ($unit) => self::blocked($unit, (int) $config['max_attempts']))->count();
        if ($blocked === 0) {
            return 0;
        }
        $gateway = $config['gateway'];
        $perPart = (int) ceil($gateway['max_input_tokens'] * $gateway['input_usd_per_million_tokens']
            + $gateway['max_output_tokens'] * $gateway['output_usd_per_million_tokens']) * $gateway['max_attempts'];
        $documentCap = min((float) $config['max_document_budget_usd'], (float) config('daily_report_ai.max_document_budget_usd'));
        if ($document->units->count() * $config['max_attempts'] * $perPart > round($documentCap * 1_000_000)) {
            return 0;
        }

        return $blocked * $perPart;
    }
}
