<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Services\AI\AiCostAlerts;
use App\Services\AI\AiCostLedger;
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
}
