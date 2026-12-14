<?php

namespace App\Services\AI;

use App\Models\WorkReportAnalysis;
use Illuminate\Support\Collection;

/** Content identity is independent of the button's UUID and the requesting manager. */
final class WorkReportAnalysisIdentity
{
    public static function feedback(?string $feedback): ?string
    {
        return $feedback === null || trim($feedback) === '' ? null : trim($feedback);
    }

    public static function fingerprint(WorkReportAnalysis $run, array $settings, ?string $feedback, ?Collection $preserved = null): string
    {
        $identity = self::base($run, WorkReportBudgetPolicy::contentSettings($settings), $feedback);
        if ($preserved !== null) {
            $identity[] = ['summary-only-v2', self::employees($preserved)];
        }

        return WorkReportSnapshot::hash($identity);
    }

    public static function full(WorkReportAnalysis $run): bool
    {
        $revision = $run->revisionRecord;
        if ($revision === null) {
            return true;
        }

        // Recognize historical full revisions without confusing summary-only revisions
        // (whose employee feedback/outputs can differ) with a full regeneration.
        return in_array($revision->fingerprint, [
            WorkReportSnapshot::hash(self::base($run, $run->analysis_config, $revision->review_feedback)),
            self::fingerprint($run, $run->analysis_config, $revision->review_feedback),
        ], true);
    }

    public static function employees(Collection $units): string
    {
        return WorkReportSnapshot::hash($units->sortBy('unit_key')->map(function ($unit): array {
            $input = $unit->input;
            $input = self::input($input);

            return ['input' => $input, 'result' => $unit->result];
        })->values()->all());
    }

    public static function input(array $input): array
    {
        unset($input['_reused_from_unit_id'], $input['_reused_from_usage_record_id'],
            $input['_previous_attempts'], $input['_previous_unit_id'], $input['_interrupted_retry']);

        return $input;
    }

    private static function base(WorkReportAnalysis $run, array $settings, ?string $feedback): array
    {
        return [$run->scope_hash, $run->source_hash, $run->snapshot['period'], $run->department_id,
            $settings, self::feedback($feedback)];
    }
}
