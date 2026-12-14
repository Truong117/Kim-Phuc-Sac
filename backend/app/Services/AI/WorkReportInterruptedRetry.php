<?php

namespace App\Services\AI;

use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Models\WorkReportAnalysisUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/** Explicit, one-time recovery; never reset the original attempt or its possible cost. */
final class WorkReportInterruptedRetry
{
    public static function eligible(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit): bool
    {
        return (bool) config('work_report_ai.enabled')
            && in_array($run->status, ['partial', 'failed'], true)
            && WorkReportAnalysisOutput::canExecute($run->analysis_config)
            && str_starts_with($unit->unit_key, 'employee:')
            && $unit->status === 'failed' && $unit->result === null
            && in_array($unit->error_code, ['AI_OUTCOME_UNKNOWN', 'AI_OUTCOME_REVIEW_REQUIRED'], true)
            && $unit->attempts >= 1
            && $unit->attempts < min((int) $run->analysis_config['unit_attempts'], max(1, (int) config('work_report_ai.unit_attempts', 2)))
            && ! isset($unit->input['_interrupted_retry']);
    }

    public static function approved(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit): bool
    {
        $receipt = $unit->input['_interrupted_retry'] ?? null;

        return is_array($receipt) && str_starts_with($unit->unit_key, 'employee:')
            && ($receipt['unit_id'] ?? null) === (int) $unit->id
            && ($receipt['analysis_id'] ?? null) === (int) $run->id
            && ($receipt['source_hash'] ?? null) === $run->source_hash
            && ($receipt['input_hash'] ?? null) === WorkReportSnapshot::hash(WorkReportAnalysisIdentity::input($unit->input));
    }

    public function retry(User $viewer, int $id, int $unitId, string $key): WorkReportAnalysis
    {
        $analyses = app(WorkReportAnalysisService::class);
        $run = $analyses->show($viewer, $id);
        DB::transaction(function () use ($analyses, $viewer, $run, $unitId, $key): void {
            $run = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($run->id);
            $unit = $run->units()->lockForUpdate()->findOrFail($unitId);
            $receipt = $unit->input['_interrupted_retry'] ?? null;
            if (is_array($receipt) && ($receipt['key'] ?? null) === $key && self::approved($run, $unit)) {
                return; // A lost HTTP response must not authorize another attempt.
            }
            if (! self::eligible($run, $unit)
                || $run->units()->whereIn('status', ['pending', 'running', 'waiting'])->exists()) {
                throw ValidationException::withMessages(['unit_id' => 'Phần này không còn đủ điều kiện khôi phục. Hãy tải lại; không có lượt AI mới được tạo.']);
            }
            $previous = $unit->input['_previous_unit_id'] ?? null;
            if ($previous !== null && WorkReportAnalysisUnit::query()->whereKey($previous)->whereIn('status', ['pending', 'running'])->exists()) {
                throw ValidationException::withMessages(['unit_id' => 'Lượt trước vẫn đang xử lý. Chưa thể khôi phục.']);
            }
            $input = $unit->input;
            $receipt = ['key' => $key, 'unit_id' => (int) $unit->id, 'analysis_id' => (int) $run->id,
                'approved_by' => (int) $viewer->id, 'approved_at' => now()->toIso8601String(),
                'prior_error' => $unit->error_code, 'prior_attempts' => (int) $unit->attempts,
                'source_hash' => $run->source_hash, 'input_hash' => WorkReportSnapshot::hash(WorkReportAnalysisIdentity::input($input))];
            $unit->update(['input' => [...$input, '_interrupted_retry' => $receipt], 'status' => 'pending',
                'error_code' => null, 'lease_token' => null, 'leased_until' => null]);
            $summary = $run->units()->where('unit_key', 'summary')->firstOrFail();
            // Keep the saved summary. Only an explicit summary regeneration may replace it.
            $summary->update(['input' => [...$summary->input, '_employee_recovery_pending' => true]]);
            $run->update(['status' => 'pending', 'completed_at' => null]);
            DB::afterCommit(function () use ($analyses, $run, $unit, $viewer): void {
                Log::notice('Work report interrupted retry approved', ['analysis_id' => $run->id,
                    'unit_id' => $unit->id, 'approved_by' => $viewer->id]);
                $analyses->dispatchUnit((int) $unit->id);
            });
        });

        return $run->refresh();
    }
}
