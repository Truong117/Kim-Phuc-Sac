<?php

namespace App\Http\Controllers;

use App\Services\Assistant\AssistantAccess;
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

        return response()->json([...$menu, 'at' => $now->toIso8601String()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function feedback(Request $request, AssistantAccess $access): JsonResponse
    {
        $menu = $access->menu($request->user());
        $input = $request->validate(['topic' => 'required|string|max:24', 'helpful' => 'required|boolean']);
        abort_if(array_diff(array_keys($request->all()), array_keys($input)), 422);
        abort_unless(in_array($input['topic'], $menu['topics'], true), 403);
        Log::info('assistant.feedback', ['topic' => $input['topic'], 'helpful' => (bool) $input['helpful']]);

        return response()->json(null, 204);
    }
}
