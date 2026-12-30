<?php

namespace App\Services\AI;

use App\Models\AiBudgetPeriod;
use App\Models\AiCostBalanceCheckpoint;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Manual wallet movements and the existing immutable charge ledger; never calls a provider. */
final class AiCostWallet
{
    private function points(int $org)
    {
        return AiCostBalanceCheckpoint::query()->where('organization_id', $org)->where('environment', config('app.env'));
    }

    public function record(User $actor, array $data, bool $legacy = false): void
    {
        $org = app(AiCostAlertAccess::class)->organization($actor);
        abort_unless(app(AiCostAlerts::class)->ready(), 503, 'AI_COST_ALERT_MIGRATION_REQUIRED');
        $kind = $data['kind'] ?? 'reconcile';
        $amount = AiCostLedger::microusd($data['amount_usd'] ?? $data['balance_usd']);
        $note = $data['note'] ?? null;
        DB::transaction(function () use ($org, $actor, $data, $kind, $amount, $note, $legacy): void {
            Organization::query()->whereKey($org)->lockForUpdate()->firstOrFail();
            $existing = $this->points($org)->where('request_key', strtolower($data['request_key']))->first();
            if ($existing !== null) {
                $originalInput = $existing->input_microusd ?? $existing->balance_microusd;
                abort_unless((int) $existing->created_by === (int) $actor->id && $existing->kind === $kind
                    && (int) $originalInput === $amount && $existing->note === $note, 409, 'AI_BALANCE_REQUEST_CHANGED');

                return; // Same receipt never adds again or erases charges incurred since the first save.
            }
            AiBudgetPeriod::query()->firstOrCreate(['environment' => config('app.env'), 'provider' => 'openai', 'billing_period' => now('UTC')->format('Y-m')],
                ['reserved_cost_microusd' => 0, 'spent_cost_microusd' => 0]);
            AiBudgetPeriod::query()->where('environment', config('app.env'))->whereIn('provider', AiCostLedger::openAiPools())->orderBy('id')->lockForUpdate()->get();
            $point = $this->points($org)->latest('id')->first();
            if (! $legacy) {
                abort_unless(($point ? (int) $point->id : null) === (isset($data['expected_checkpoint_id']) ? (int) $data['expected_checkpoint_id'] : null), 409, 'AI_BALANCE_CHECKPOINT_CHANGED');
            }
            $total = AiCostLedger::total($org);
            $before = $point ? (int) $point->balance_microusd - ($total - (int) $point->ledger_total_microusd) : null;
            abort_if($point && $total < (int) $point->ledger_total_microusd, 409, 'AI_COST_LEDGER_REQUIRES_REVIEW');
            if ($kind === 'topup' && ($before === null || $amount <= 0)) {
                throw ValidationException::withMessages(['amount_usd' => 'Cần đối chiếu số dư ban đầu và nhập số tiền nạp thêm lớn hơn 0.']);
            }
            $after = $kind === 'topup' ? $before + $amount : $amount;
            if (abs($after) > 9999999999999) {
                throw ValidationException::withMessages(['amount_usd' => 'Số dư vượt phạm vi theo dõi cho phép.']);
            }
            $this->points($org)->create(['organization_id' => $org, 'environment' => config('app.env'), 'created_by' => $actor->id,
                'request_key' => strtolower($data['request_key']), 'kind' => $kind, 'input_microusd' => $amount,
                'previous_balance_microusd' => $before, 'adjustment_microusd' => $after - ($before ?? 0),
                'balance_microusd' => $after, 'ledger_total_microusd' => $total,
                'last_ledger_id' => (int) (AiCostLedger::entries($org)->max('id') ?? 0), 'note' => $note, 'recorded_at' => now('UTC')]);
        });
    }

    public function balance(int $org): ?array
    {
        $point = $this->points($org)->latest('id')->first();
        if ($point === null) {
            return null;
        }
        $spent = AiCostLedger::total($org) - (int) $point->ledger_total_microusd;
        abort_if($spent < 0, 409, 'AI_COST_LEDGER_REQUIRES_REVIEW');
        $verified = $this->points($org)->where('kind', 'reconcile')->latest('id')->first();
        $reserved = AiCostLedger::reservations($org);
        $remaining = (int) $point->balance_microusd - $spent;

        return ['checkpoint_id' => $point->id, 'checkpoint_kind' => $point->kind,
            'checkpoint_microusd' => (int) $point->balance_microusd, 'spent_since_microusd' => $spent,
            'uncertain_microusd' => (int) AiCostLedger::entries($org)->where('id', '>', $verified?->last_ledger_id ?? $point->last_ledger_id)->where('measured', false)->sum('cost_microusd'),
            'remaining_microusd' => $remaining, 'reserved_microusd' => $reserved, 'available_microusd' => $remaining - $reserved,
            'recorded_at' => $point->recorded_at->toISOString(), 'recorded_at_local' => $point->recorded_at->setTimezone(AiCostSummary::TIMEZONE)->format('H:i d/m/Y'),
            'verified_at' => $verified?->recorded_at->toISOString(),
            'verified_at_local' => $verified?->recorded_at->setTimezone(AiCostSummary::TIMEZONE)->format('H:i d/m/Y'),
            'verified_balance_microusd' => $verified ? (int) $verified->balance_microusd : null,
            'stale' => $verified === null || $verified->recorded_at->lessThan(now()->subDays(7))];
    }

    public function history(int $org, ?string $cursor = null): array
    {
        $charges = AiCostLedger::entries($org)->select('id', 'occurred_at')->selectRaw("'charge' as event_type, id * 2 as position");
        $points = $this->points($org)->select('id')->selectRaw("recorded_at as occurred_at, 'checkpoint' as event_type, last_ledger_id * 2 + 1 as position");
        // Ledger sequence resolves same-second settlements and multiple manual movements without inventing ordering.
        $page = DB::query()->fromSub($charges->unionAll($points->toBase()), 'events')->orderByDesc('position')->orderByDesc('id')
            ->cursorPaginate(20, ['*'], 'cursor', $cursor);
        $items = collect($page->items());
        $manual = $this->points($org)->whereIn('id', $items->where('event_type', 'checkpoint')->pluck('id'))->get()->keyBy('id');
        $authors = User::query()->whereIn('id', $manual->pluck('created_by'))->pluck('name', 'id');
        $chargeIds = $items->where('event_type', 'charge')->pluck('id');
        $anchor = DB::table('ai_cost_balance_checkpoints as p')->where('p.organization_id', $org)->where('p.environment', config('app.env'))
            ->whereColumn('p.last_ledger_id', '<', 'c.id')->orderByDesc('p.id')->limit(1);
        $anchors = DB::table('ai_cost_charge_entries as c')->where('c.organization_id', $org)->where('c.environment', config('app.env'))->whereIn('c.id', $chargeIds)
            ->select('c.*')->selectSub((clone $anchor)->select('p.balance_microusd'), 'anchor_balance')
            ->selectSub((clone $anchor)->select('p.last_ledger_id'), 'anchor_last_ledger_id');
        $measured = DB::query()->fromSub($anchors, 's')->select('s.*')->selectSub(
            DB::table('ai_cost_charge_entries as x')->where('x.organization_id', $org)->where('x.environment', config('app.env'))
                ->whereColumn('x.id', '>', 's.anchor_last_ledger_id')->whereColumn('x.id', '<=', 's.id')->selectRaw('COALESCE(SUM(x.cost_microusd), 0)'),
            'spent_from_anchor')->get()->keyBy('id');

        return ['entries' => $items->map(function ($event) use ($manual, $authors, $measured): array {
            if ($event->event_type === 'checkpoint') {
                $point = $manual[$event->id];

                return ['id' => 'checkpoint:'.$point->id, 'kind' => $point->kind === 'reconcile' && $point->input_microusd !== null && $point->previous_balance_microusd === null ? 'initial' : $point->kind,
                    'delta_microusd' => $point->adjustment_microusd === null ? null : (int) $point->adjustment_microusd,
                    'balance_before_microusd' => $point->previous_balance_microusd === null ? null : (int) $point->previous_balance_microusd,
                    'balance_after_microusd' => (int) $point->balance_microusd, 'occurred_at' => $point->recorded_at->toISOString(),
                    'actor_name' => $authors[$point->created_by] ?? null, 'note' => $point->note, 'feature' => null, 'measured' => null];
            }
            $charge = $measured[$event->id];
            $after = $charge->anchor_balance === null ? null : (int) $charge->anchor_balance - (int) $charge->spent_from_anchor;

            return ['id' => 'charge:'.$charge->id, 'kind' => 'charge', 'delta_microusd' => -(int) $charge->cost_microusd,
                'balance_before_microusd' => $after === null ? null : $after + (int) $charge->cost_microusd, 'balance_after_microusd' => $after,
                'occurred_at' => CarbonImmutable::parse($charge->occurred_at, 'UTC')->toISOString(),
                'actor_name' => null, 'note' => null, 'feature' => $charge->feature, 'measured' => (bool) $charge->measured];
        })->values()->all(), 'next_cursor' => $page->nextCursor()?->encode()];
    }
}
