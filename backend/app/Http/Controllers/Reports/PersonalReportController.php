<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Services\AI\PersonalWeeklyReport;
use App\Services\AI\ReportPeriodInput;
use App\Services\AI\WorkReportSnapshot;
use App\Services\Reports\WeeklyReportWord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The viewer is always the authenticated user; this controller never queues AI. */
final class PersonalReportController extends Controller
{
    private function read(Request $request, PersonalWeeklyReport $reports): array
    {
        [$end, $days] = ReportPeriodInput::filters($request, personal: true);
        app(WorkReportSnapshot::class)->period($end, $days);

        return $reports->read($request->user(), $end, $days);
    }

    public function __invoke(Request $request, PersonalWeeklyReport $reports): JsonResponse
    {
        return response()->json(['data' => $this->read($request, $reports)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function periods(Request $request, PersonalWeeklyReport $reports): JsonResponse
    {
        return response()->json(['data' => $reports->periods($request->user(), null)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, PersonalWeeklyReport $reports, WeeklyReportWord $word): BinaryFileResponse
    {
        $input = $request->validate(['version' => ['required', 'string', 'size:64']]);
        $report = $this->read($request, $reports);
        abort_unless($report['status'] === 'completed' && hash_equals($report['export_version'] ?? '', $input['version']),
            409, 'Báo cáo đã thay đổi. Vui lòng tải lại trước khi xuất Word.');

        return $word->download($report['period'], [$report['employee']], context: $report['is_mock'] ? 'Dữ liệu mô phỏng' : null);
    }
}
