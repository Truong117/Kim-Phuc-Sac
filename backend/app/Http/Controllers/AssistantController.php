<?php

namespace App\Http\Controllers;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantQueries;
use App\Services\ReportClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AssistantController
{
    public function __invoke(Request $request, AssistantAccess $access, ReportClock $clock): JsonResponse
    {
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
        }

        return response()->json([...$menu, 'at' => $now->toIso8601String()])
            ->header('Cache-Control', 'private, no-store');
    }
}
