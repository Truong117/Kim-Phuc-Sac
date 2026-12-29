<?php

namespace App\Services\Assistant;

use App\Models\AiBudgetPeriod;
use App\Models\AiUsageRecord;
use App\Services\AI\AiCostLedger;
use App\Services\AI\AiGatewayException;
use App\Services\AI\AiGatewayRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dedicated monthly bucket. The provider on each call is still OpenAI, so
 * measured charges reach the common wallet without spending report reserves.
 */
final class AssistantAiBudget
{
    public const POOL = 'openai-assistant';

    private const FEATURES = ['assistant_intent', 'assistant_draft'];

    public function limit(): int
    {
        $limit = min(2, (float) config('assistant_ai.monthly_usd', 0));
        $overall = config('assistant_ai.total_monthly_usd');
        if ($overall !== null) {
            // Preserve the full allowance of the existing shared OpenAI period,
            // including money that scheduled reports have not yet reserved.
            $reports = max(0, (float) config('kps_ai.monthly_budget_usd'),
                (float) config('work_report_ai.gateway.monthly_budget_usd'),
                (float) config('daily_report_ai.gateway.monthly_budget_usd'));
            $limit = min($limit, (float) $overall - $reports);
        }

        return max(0, (int) round($limit * 1_000_000));
    }

    public function period(): array
    {
        return [
            'environment' => (string) config('app.env'),
            'provider' => self::POOL,
            'billing_period' => now('UTC')->format('Y-m'),
        ];
    }

    public function level(int $used): string
    {
        $limit = $this->limit();

        return match (true) {
            $used >= $limit => 'exhausted',
            $used * 10 >= $limit * 9 => 'paused',
            $used * 10 >= $limit * 7 => 'warning',
            default => 'normal',
        };
    }

    public function summary(int $organization): array
    {
        $period = $this->period();
        $rows = AiUsageRecord::query()->where('organization_id', $organization)
            ->whereIn('feature', self::FEATURES)
            ->whereHas('budgetPeriod', fn ($q) => $q->where($period))
            ->selectRaw('COUNT(*) AS calls, AVG(duration_ms) AS average_ms, COUNT(error_code) AS errors,
                SUM(estimated_cost_microusd) AS spent, SUM(reserved_cost_microusd) AS reserved')
            ->firstOrFail();
        $spent = (int) $rows->spent;
        $reserved = (int) $rows->reserved;

        return [
            'period' => $period['billing_period'], 'limit' => $this->limit() / 1_000_000,
            'spent' => $spent / 1_000_000, 'reserved' => $reserved / 1_000_000,
            'calls' => (int) $rows->calls, 'errors' => (int) $rows->errors,
            'avg_ms' => (int) round((float) $rows->average_ms),
            'level' => $this->level($spent + $reserved),
        ];
    }

    public function quota(int $organization, int $actor, ?string $fingerprint = null): array
    {
        // VN day may straddle a UTC billing period. Always count calls by their
        // actual start instant and group an intent + confirmed draft as one turn.
        $start = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay()->utc();
        $calls = AiUsageRecord::query()->where('organization_id', $organization)
            ->where('requested_by_user_id', $actor)->whereIn('feature', self::FEATURES)
            ->whereHas('budgetPeriod', fn ($q) => $q->where('provider', self::POOL)
                ->where('environment', config('app.env')))
            ->where('started_at', '>=', $start)->where('started_at', '<', $start->addDay())
            ->when($fingerprint !== null, fn ($q) => $q->lockForUpdate())
            ->get(['feature', 'request_fingerprint', 'status']);

        return [
            'remaining' => max(0, 10 - $calls->pluck('request_fingerprint')->uniqueStrict()->count()),
            'drafts_remaining' => max(0, 3 - $calls->where('feature', 'assistant_draft')->count()),
            'intent_complete' => $fingerprint !== null && $calls->where('feature', 'assistant_intent')
                ->where('status', 'completed')->containsStrict('request_fingerprint', $fingerprint),
        ];
    }

    public function reserve(AiGatewayRequest $request, string $model, int $amount): AiUsageRecord
    {
        return DB::transaction(function () use ($request, $model, $amount) {
            $period = AiBudgetPeriod::query()->firstOrCreate($this->period());
            $period = AiBudgetPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            $feature = $request->feature;
            $draft = $feature === 'assistant_draft';
            $used = $period->spent_cost_microusd + $period->reserved_cost_microusd;
            $level = $this->level($used);

            if ($amount <= 0 || $used + $amount > $this->limit() || ($draft && $level === 'paused')) {
                throw new AiGatewayException('AI_BUDGET_EXCEEDED', 'Assistant budget unavailable.', noExecution: true);
            }

            // The unique constraint covers org + feature + fingerprint across
            // periods. Changed inputs or retries must never buy a second reply.
            $key = ['organization_id' => $request->organizationId, 'feature' => $feature,
                'request_fingerprint' => $request->idempotencyKey];
            if (AiUsageRecord::query()->where($key)->lockForUpdate()->first(['id'])) {
                throw new AiGatewayException('AI_DUPLICATE_REQUEST', 'Duplicate assistant turn.', noExecution: true);
            }

            $quota = $this->quota($request->organizationId, $request->requestedByUserId, $request->idempotencyKey);
            if (! $quota['remaining'] && ! ($draft && $quota['intent_complete'])) {
                throw new AiGatewayException('AI_DAILY_LIMIT', 'Daily assistant limit reached.', noExecution: true);
            }
            if ($draft && ! $quota['drafts_remaining']) {
                throw new AiGatewayException('AI_DRAFT_LIMIT', 'Draft limit reached.', noExecution: true);
            }

            $period->increment('reserved_cost_microusd', $amount);
            $call = AiUsageRecord::query()->create([
                ...$key,
                'ai_budget_period_id' => $period->id,
                'requested_by_user_id' => $request->requestedByUserId,
                'provider' => 'openai', 'model' => $model, 'status' => 'running',
                'started_at' => now('UTC'), 'reservation_version' => 1,
                'reserved_cost_microusd' => $amount,
            ]);
            if ($level !== $this->level($used + $amount)) {
                Log::warning('assistant.budget.threshold', [
                    'period' => $period->billing_period, 'level' => $this->level($used + $amount),
                ]);
            }

            return $call;
        }, 3);
    }

    /**
     * Unknown charges stay reserved, including after month end. A trusted
     * reconciliation can supply final usage once under the original period lock.
     */
    public function settle(AiUsageRecord $record, ?int $input, ?int $output, int $duration, ?string $error): int
    {
        return DB::transaction(function () use ($record, $input, $output, $duration, $error) {
            $period = AiBudgetPeriod::query()->whereKey($record->ai_budget_period_id)
                ->where('environment', config('app.env'))->where('provider', self::POOL)
                ->lockForUpdate()->firstOrFail();
            $call = AiUsageRecord::query()->whereKey($record->id)->where('ai_budget_period_id', $period->id)
                ->whereIn('feature', self::FEATURES)->lockForUpdate()->firstOrFail();
            if ($call->status !== 'running') {
                return $call->estimated_cost_microusd;
            }

            $call->fill(['duration_ms' => $duration, 'attempts' => 1,
                'input_tokens' => $input, 'output_tokens' => $output]);
            if ($input === null || $output === null) {
                $call->fill(['error_code' => $error ?? 'AI_USAGE_PENDING'])->save();

                return 0;
            }

            $amount = AssistantAiGateway::price($call->model, $input, $output);
            $period->fill([
                'reserved_cost_microusd' => $period->reserved_cost_microusd - $call->reserved_cost_microusd,
                'spent_cost_microusd' => $period->spent_cost_microusd + $amount,
            ])->save();
            $call->fill([
                'status' => $error === null ? 'completed' : 'failed', 'error_code' => $error,
                'reserved_cost_microusd' => 0, 'estimated_cost_microusd' => $amount,
                'completed_at' => now('UTC'),
            ])->save();
            AiCostLedger::record($call, $period);

            return $amount;
        }, 3);
    }
}
