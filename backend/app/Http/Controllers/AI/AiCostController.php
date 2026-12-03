<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Services\AI\AiCostSummary;
use App\Services\KpsMembershipResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AiCostController extends Controller
{
    public function __invoke(Request $request, KpsMembershipResolver $memberships, AiCostSummary $costs): JsonResponse
    {
        $filters = $request->validate([
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'feature' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9._-]+$/'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9._:\/-]+$/'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ]);
        $today = CarbonImmutable::now(AiCostSummary::TIMEZONE)->startOfDay();
        $start = isset($filters['start_date']) ? CarbonImmutable::parse($filters['start_date'], AiCostSummary::TIMEZONE) : $today->startOfMonth();
        $end = isset($filters['end_date']) ? CarbonImmutable::parse($filters['end_date'], AiCostSummary::TIMEZONE) : $today;
        if ($start->gt($end) || $start->diffInDays($end) > 92 || $end->gt($today)) {
            throw ValidationException::withMessages(['end_date' => ['Chọn khoảng ngày hợp lệ, tối đa 93 ngày và không vượt quá hôm nay.']]);
        }

        $membership = $memberships->activeMembershipFor($request->user());
        abort_unless($membership, 403);

        return response()->json(['data' => $costs->read($membership->organization_id, $start, $end, $filters)])
            ->header('Cache-Control', 'private, no-store');
    }
}
