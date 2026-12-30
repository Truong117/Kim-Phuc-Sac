<?php

namespace App\Http\Controllers;

use App\Services\AI\AiGatewayException;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantDrafts;
use App\Services\Assistant\AssistantIntent;
use App\Services\Assistant\AssistantPilot;
use App\Services\Assistant\AssistantQueries;
use App\Services\ReportClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class AssistantController
{
    public function __invoke(Request $request, AssistantAccess $access, ReportClock $clock): JsonResponse
    {
        $start = hrtime(true);
        $viewer = $request->user();
        $menu = $access->menu($viewer);
        $input = $request->validate([
            'topic' => 'sometimes|string|max:24',
            'page' => 'sometimes|integer|min:1|max:10000',
            'window' => 'sometimes|in:today,upcoming',
            'days' => 'sometimes|integer|in:1,7,30',
        ]);
        abort_if(array_diff(array_keys($request->query()), array_keys($input)), 422);
        $now = $clock->now();
        if (isset($input['topic'])) {
            abort_unless(in_array($input['topic'], $menu['topics'], true), 403);
            $menu['result'] = app(AssistantQueries::class)->read($viewer, $input, $now);
            Log::info('assistant.lookup', ['topic' => $input['topic'], 'ms' => (int) ((hrtime(true) - $start) / 1000000)]);
        }

        $pilot = app(AssistantPilot::class)->describe($viewer, $menu);
        if ($pilot !== null) {
            $menu['ai'] = $pilot;
        }

        return response()->json([...$menu, 'at' => $now->toIso8601String()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function feedback(Request $request, AssistantAccess $access): JsonResponse
    {
        $menu = $access->menu($request->user());
        $input = $request->validate([
            'topic' => 'required|string|max:24', 'helpful' => 'required|boolean',
            'reason' => 'sometimes|string|in:scope,period,data,unclear',
        ]);
        abort_if(array_diff(array_keys($request->all()), array_keys($input)), 422);
        abort_unless(in_array($input['topic'], $menu['topics'], true), 403);
        Log::info('assistant.feedback', ['topic' => $input['topic'], 'helpful' => (bool) $input['helpful'],
            'reason' => $input['reason'] ?? null]);

        return response()->json(null, 204);
    }

    public function ai(Request $request, AssistantPilot $pilot, string $action): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($pilot->allows($viewer), 403);
        abort_unless($request->isJson() && $request->expectsJson() && ! $request->query(), 422);
        $confirmed = ['requestId' => 'required|uuid', 'consent' => 'required|accepted'];
        $ticket = ['token' => 'required|string|size:64'];
        $rules = match ($action) {
            'intent' => $confirmed + [
                'question' => 'required|string|max:400',
                'previous' => 'sometimes|array:topic,page,window,days',
                'previous.topic' => 'required_with:previous|string|max:24',
                'previous.page' => 'sometimes|integer|min:1|max:10000',
                'previous.window' => 'sometimes|in:today,upcoming',
                'previous.days' => 'sometimes|integer|in:1,7,30',
            ],
            'draft' => $confirmed + $ticket,
            'verify' => $ticket,
            'preview' => null, // Validated per template in AssistantDrafts.
            default => abort(404),
        };
        $input = $request->json()->all();
        if ($rules !== null) {
            $validated = $request->validate($rules);
            abort_if(array_diff_key($input, $validated), 422);
            $input = $validated;
        }
        if (isset($input['consent'])) {
            abort_unless($input['consent'] === true, 422);
        }
        if (isset($input['previous'])) {
            $previous = $input['previous'];
            abort_if(! isset($previous['topic']) || (isset($previous['days']) && $previous['topic'] !== 'history')
                || (isset($previous['window']) && $previous['topic'] !== 'care'), 422);
        }
        try {
            $service = app(AssistantDrafts::class);
            $data = match ($action) {
                'intent' => app(AssistantIntent::class)->resolve($viewer, $input),
                'preview' => $service->preview($viewer, $input),
                'draft' => $service->generate($viewer, $input['token'], $input['requestId']),
                'verify' => $service->verify($viewer, $input['token']),
            };
        } catch (AiGatewayException $exception) {
            $status = match ($exception->errorCode) {
                'AI_BUDGET_EXCEEDED', 'AI_DAILY_LIMIT', 'AI_DRAFT_LIMIT' => 429,
                'AI_DUPLICATE_REQUEST' => 409,
                default => 503,
            };

            return response()->json(['message' => 'AI_UNAVAILABLE'], $status)->header('Cache-Control', 'private, no-store');
        }

        return response()->json($data, $action === 'verify' ? 204 : 200)->header('Cache-Control', 'private, no-store');
    }
}
