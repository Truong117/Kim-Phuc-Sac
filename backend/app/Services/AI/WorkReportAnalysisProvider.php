<?php

namespace App\Services\AI;

use App\Models\WorkReportAnalysis;
use App\Models\WorkReportAnalysisUnit;

class WorkReportAnalysisProvider
{
    public function cached(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit, array $input): ?array
    {
        if ($run->analysis_config['driver'] !== 'openai') {
            return null;
        }
        [$gateway, $request] = $this->request($run, $unit, $input);
        $approved = WorkReportInterruptedRetry::approved($run, $unit);
        try {
            $response = $gateway->cached($request);
        } catch (AiGatewayException $exception) {
            if (! $approved || $exception->errorCode !== 'AI_OUTCOME_REVIEW_REQUIRED') {
                throw $exception;
            }
            $response = null;
        }
        if ($approved && $response === null) {
            [$gateway, $request] = $this->request($run, $unit, $input, true);
            $response = $gateway->cached($request);
        }
        if (! $approved && $response === null && ($unit->attempts > 1 || isset($unit->input['_previous_unit_id']))) {
            $original = isset($unit->input['_previous_unit_id'])
                ? WorkReportAnalysisUnit::query()->find($unit->input['_previous_unit_id']) : $unit;
            if ($original !== null) {
                $originalRun = WorkReportAnalysis::query()->findOrFail($original->work_report_analysis_id);
                if ((int) $originalRun->organization_id !== (int) $run->organization_id || $originalRun->scope_hash !== $run->scope_hash) {
                    throw new AiGatewayException('AI_INVALID_REQUEST', 'Cached input scope mismatch.', noExecution: true);
                }
                if ($original->id !== $unit->id && in_array($original->status, ['pending', 'running'], true)) {
                    if ($original->status === 'running' && $original->leased_until?->isPast()) {
                        throw new AiGatewayException('AI_OUTCOME_REVIEW_REQUIRED', 'The previous outcome needs reconciliation.', noExecution: true);
                    }
                    throw new AiGatewayException('AI_DUPLICATE_IN_PROGRESS', 'Equivalent employee content is already queued.', true, noExecution: true);
                }
                if (WorkReportBudgetPolicy::uncertain($original->error_code)) {
                    throw new AiGatewayException('AI_OUTCOME_REVIEW_REQUIRED', 'The previous outcome needs reconciliation.', noExecution: true);
                }
                // Read a pre-upgrade attempt under its original run/unit identity too.
                $legacyKey = 'work-analysis:'.$originalRun->id.':'.$original->unit_key
                    .(($original->input['_consolidate'] ?? false) ? ':'.substr(WorkReportSnapshot::hash($input), 0, 32) : '');
                $legacy = new AiGatewayRequest($request->organizationId, $request->requestedByUserId, $request->feature,
                    $legacyKey, $request->instructions, $request->input, $request->schemaName, $request->schema,
                    $request->maxOutputTokens, $request->reasoningEffort);
                $response = $gateway->cached($legacy);
            }
        }

        return $response === null ? null : $this->payload($response);
    }

    public function analyze(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit, array $input): array
    {
        $settings = $run->analysis_config;
        WorkReportAnalysisOutput::assertExecutable($settings);
        if ($settings['driver'] === 'fake') {
            if ($unit->unit_key === WorkReportModelRouting::MANAGEMENT) {
                $claims = $input['parts'][0]['attention'] ?? [];
                $result = ['recommendations' => array_map(fn ($claim) => WorkReportDecision::fake($claim, true), $claims)];
            } else {
                $result = WorkReportAnalysisOutput::fake($input);
                if (isset($settings['management'])) {
                    $result['recommendations'] = [];
                }
            }

            return ['result' => WorkReportEvidence::references($result, $input), 'usage_record_id' => null,
                'input_tokens' => null, 'output_tokens' => null, 'cost_microusd' => null];
        }
        if ($settings['driver'] !== 'openai') {
            throw new AiGatewayException('AI_NOT_CONFIGURED', 'Unsupported provider.');
        }
        $cached = $this->cached($run, $unit, $input);
        if ($cached !== null) {
            return $cached;
        }
        [$gateway, $request] = $this->request($run, $unit, $input, WorkReportInterruptedRetry::approved($run, $unit));

        return $this->payload($gateway->respond($request));
    }

    private function request(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit, array $input, bool $interruptedRetry = false): array
    {
        $settings = WorkReportModelRouting::forUnit($run->analysis_config, $unit->unit_key);
        WorkReportAnalysisOutput::assertExecutable($settings);
        $tokens = WorkReportExecutionPolicy::outputTokens($settings, str_starts_with($unit->unit_key, 'summary'));
        $gateway = new OpenAiGateway([...WorkReportBudgetPolicy::gateway($settings), 'max_output_tokens' => $tokens,
            'work_report_content_guard' => true,
            ...($interruptedRetry ? ['max_attempts' => 1] : []),
            'max_content_executions' => $interruptedRetry ? 1 : min((int) $settings['unit_attempts'], max(1, (int) config('work_report_ai.unit_attempts', 2)))]);
        $stage = match (true) {
            $unit->unit_key === WorkReportModelRouting::MANAGEMENT => 'management',
            str_starts_with($unit->unit_key, 'employee:') => 'employee',
            str_starts_with($unit->unit_key, 'summary:batch:') => 'summary_batch',
            default => 'summary',
        };
        if ($stage === 'management') {
            $schemaName = 'kps_work_report_management_v1';
            $schema = WorkReportManagementContract::schema();
            $instructions = WorkReportManagementContract::instructions();
        } else {
            $summaryContract = $stage !== 'employee' && WorkReportSummaryContract::enabled($settings);
            $schemaName = $summaryContract ? 'kps_work_report_summary_v1' : 'kps_work_report_analysis_v3_2';
            $schema = $summaryContract ? WorkReportSummaryContract::schema() : WorkReportAnalysisOutput::schema();
            $instructions = WorkReportAnalysisOutput::instructions($settings)
                .($summaryContract ? "\n".WorkReportSummaryContract::instructions() : '');
            if (isset($settings['management'])) {
                $schema['properties']['recommendations']['maxItems'] = 0;
                $instructions .= "\n".WorkReportManagementContract::dailyInstructions();
            }
        }
        // The gateway additionally hashes the exact prepared input, instructions, schema,
        // model and output limit. Unit/run IDs and requester UUIDs must not reset execution.
        $key = WorkReportSnapshot::hash([(string) config('app.env'), $run->scope_hash,
            $run->snapshot['period'], $stage, $stage === 'employee' ? ($unit->input['employee_id'] ?? null) : null]);
        $request = new AiGatewayRequest(
            organizationId: (int) $run->organization_id,
            requestedByUserId: (int) $run->requested_by_user_id,
            feature: 'work_report_analysis', idempotencyKey: 'work-content-v1:'.$key.($interruptedRetry ? ':interrupted-retry-v1' : ''),
            instructions: $instructions, input: $input, schemaName: $schemaName, schema: $schema,
            maxOutputTokens: $tokens,
        );

        return [$gateway, $request];
    }

    private function payload(AiGatewayResult $response): array
    {
        return ['result' => $response->result, 'usage_record_id' => $response->usageRecordId, 'cached' => $response->cached,
            'input_tokens' => $response->cached ? 0 : $response->inputTokens,
            'output_tokens' => $response->cached ? 0 : $response->outputTokens,
            'cost_microusd' => $response->cached ? 0
                : ($response->inputTokens === null || $response->outputTokens === null ? null : $response->estimatedCostMicrousd)];
    }
}
