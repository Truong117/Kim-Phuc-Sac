<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Services\Mail\MailAccess;
use App\Services\Mail\ReportAutomationMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ReportAutomationMonitorController extends Controller
{
    public function index(Request $request, MailAccess $access, ReportAutomationMonitor $monitor): JsonResponse
    {
        $member = $access->require($request->user());
        $input = $request->validate(['start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'kind' => ['sometimes', Rule::in(['all', 'daily', 'weekly'])], 'ai_status' => ['sometimes', Rule::in(['all', ...ReportAutomationMonitor::AI_STATES])],
            'mail_status' => ['sometimes', Rule::in(['all', ...ReportAutomationMonitor::MAIL_STATES])], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        if (CarbonImmutable::parse($input['start_date'])->diffInDays(CarbonImmutable::parse($input['end_date'])) > 92) {
            throw ValidationException::withMessages(['end_date' => ['REPORT_AUTOMATION_MONITOR_RANGE_TOO_LONG']]);
        }

        return response()->json(['data' => $monitor->listing((int) $member->organization_id, $input)])->header('Cache-Control', 'private, no-store');
    }

    public function recipients(Request $request, int $id, MailAccess $access, ReportAutomationMonitor $monitor): JsonResponse
    {
        $member = $access->require($request->user());
        $input = $request->validate(['audience' => ['sometimes', Rule::in(['company', 'personal'])], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        return response()->json(['data' => $monitor->recipients((int) $member->organization_id, $id, $input['audience'] ?? 'company', (int) ($input['page'] ?? 1))])
            ->header('Cache-Control', 'private, no-store');
    }
}
