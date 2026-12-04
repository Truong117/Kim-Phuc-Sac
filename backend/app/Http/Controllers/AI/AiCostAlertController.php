<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Services\AI\AiCostAlertAccess;
use App\Services\AI\AiCostAlerts;
use App\Services\AI\AiCostLedger;
use App\Services\AI\AiCostWallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AiCostAlertController extends Controller
{
    private const MONEY = ['required', 'string', 'regex:/^\d{1,7}(?:\.\d{1,6})?$/D'];

    public function show(Request $request, AiCostAlerts $alerts): JsonResponse
    {
        return response()->json(['data' => $alerts->read($request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, AiCostAlerts $alerts): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'spike_min_usd' => self::MONEY,
            'spike_multiplier' => ['required', 'integer', 'min:2', 'max:20'], 'low_balance_usd' => self::MONEY, 'critical_balance_usd' => self::MONEY]);
        if (AiCostLedger::microusd($data['spike_min_usd']) < 10000 || AiCostLedger::microusd($data['critical_balance_usd']) >= AiCostLedger::microusd($data['low_balance_usd'])) {
            throw ValidationException::withMessages(['thresholds' => 'Ngưỡng chi phí tối thiểu từ 0.01 USD; ngưỡng rất thấp phải nhỏ hơn ngưỡng số dư thấp.']);
        }
        $alerts->save($request->user(), $data);

        return $this->show($request, $alerts);
    }

    public function checkpoint(Request $request, AiCostAlerts $alerts): JsonResponse
    {
        $data = $request->validate(['balance_usd' => ['required', 'string', 'regex:/^-?\d{1,7}(?:\.\d{1,6})?$/D'], 'request_key' => ['required', 'uuid'], 'note' => ['nullable', 'string', 'max:250']]);
        $alerts->checkpoint($request->user(), $data);

        return $this->show($request, $alerts)->setStatusCode(201);
    }

    public function walletTransaction(Request $request, AiCostWallet $wallet, AiCostAlerts $alerts): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:topup,reconcile'],
            'amount_usd' => ['required', 'string', 'regex:/^-?\d{1,7}(?:\.\d{1,6})?$/D'],
            'expected_checkpoint_id' => ['present', 'nullable', 'integer', 'min:1'],
            'request_key' => ['required', 'uuid'],
            'note' => ['required_if:kind,reconcile', 'nullable', 'string', 'max:250'],
        ]);
        $wallet->record($request->user(), $data);

        return $this->show($request, $alerts)->setStatusCode(201);
    }

    public function walletHistory(Request $request, AiCostWallet $wallet, AiCostAlerts $alerts): JsonResponse
    {
        $org = app(AiCostAlertAccess::class)->organization($request->user());
        abort_unless($alerts->ready(), 503, 'AI_COST_ALERT_MIGRATION_REQUIRED');
        $data = $request->validate(['cursor' => ['nullable', 'string', 'max:1024']]);

        return response()->json(['data' => $wallet->history($org, $data['cursor'] ?? null)])->header('Cache-Control', 'private, no-store');
    }
}
