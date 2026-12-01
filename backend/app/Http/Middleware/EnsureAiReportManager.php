<?php

namespace App\Http\Middleware;

use App\Services\AI\AiReportAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAiReportManager
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user() && app(AiReportAccess::class)->allows($request->user()), 403);

        return $next($request);
    }
}
