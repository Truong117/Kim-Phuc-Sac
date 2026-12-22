<?php

namespace App\Services\AI;

use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Models\WorkReportAnalysisUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WorkReportAnalysisWorker
{
    public function __construct(
        private readonly WorkReportAnalysisService $analyses,
        private readonly WorkReportAnalysisProvider $provider,
    ) {}

    public function process(int $unitId): void
    {
        $candidate = WorkReportAnalysisUnit::query()->findOrFail($unitId);
        $run = WorkReportAnalysis::query()->findOrFail($candidate->work_report_analysis_id);
        $token = (string) Str::uuid();
        $claimed = WorkReportAnalysisUnit::query()->whereKey($unitId)->where('status', 'pending')->update([
            'status' => 'running', 'lease_token' => $token,
            'leased_until' => now()->addSeconds($run->analysis_config['lease_seconds'] ?? 300),
            'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed !== 1) {
            return;
        }
        $unit = WorkReportAnalysisUnit::query()->findOrFail($unitId);
        $response = null;
        $runReservation = 0;
        $stage = 'prepare';
        try {
            if (! config('work_report_ai.enabled')) {
                throw new AiGatewayException('AI_FEATURE_DISABLED', 'Feature disabled.');
            }
            $this->analyses->show(User::query()->findOrFail($run->requested_by_user_id), (int) $run->id);
            // Before input synthesis, budget reservation or any provider invocation.
            WorkReportAnalysisOutput::assertExecutable($run->analysis_config);
            $input = $unit->input;
            $weekly = (int) $run->days === 7;
            $focused = WorkReportAnalysisOutput::isFocused($run->analysis_config);
            $management = $unit->unit_key === WorkReportModelRouting::MANAGEMENT;
            if ($management) {
                // Only the supplied, verified summary quotes may be used for recommendations.
                $allowed = $run->snapshot['reports'];
                unset($input['_reused_from_usage_record_id']);
            } elseif ($unit->unit_key === 'summary') {
                $parts = $run->units()->where('unit_key', 'like', 'employee:%')->where('status', 'completed')->get();
                if ($parts->isEmpty()) {
                    throw new AiGatewayException('AI_NO_VALID_PARTS', 'No valid employee parts.');
                }
                $input = ['period' => $run->snapshot['period'], 'parts' => array_column($this->summaryParts($run, $parts), 'result'),
                    'analysis_stage' => 'company_summary',
                    'review_feedback' => $run->revisionRecord?->review_feedback,
                    'missing_units' => $run->units()->where('unit_key', 'like', 'employee:%')->where('status', 'failed')->count()];
                if ($weekly || $focused) {
                    $input['source_scope'] = $input['missing_units'] === 0 && empty($run->snapshot['daily_coverage']['missing_report_ids'])
                        && ! in_array(false, array_column($input['parts'], 'employee_complete'), true)
                        ? 'complete' : 'partial';
                }
                if ($unit->input['_consolidate'] ?? false) {
                    $batches = $run->units()->whereIn('id', $unit->input['_batch_ids'])->where('status', 'completed')->get();
                    $input['parts'] = $batches->pluck('result')->all();
                    $input['summary_stage'] = 'consolidation';
                }
                // Summary uses only successful parts and their verbatim evidence, not failed source data.
                $allowed = [];
                foreach ($parts as $part) {
                    foreach ($part->input['reports'] as $report) {
                        $allowed[] = $report;
                    }
                }
                $unit->update(['input' => [...$input, ...array_intersect_key($unit->input, array_flip(['_batch_ids', '_consolidate']))]]);
            } elseif (str_starts_with($unit->unit_key, 'summary:batch:')) {
                $allowed = [];
                $parts = $run->units()->where('unit_key', 'like', 'employee:%')
                    ->where('status', 'completed')->whereIn('id', $input['_source_unit_ids'])->get();
                foreach ($parts as $part) {
                    array_push($allowed, ...$part->input['reports']);
                }
                unset($input['_source_unit_ids'], $input['_reused_from_usage_record_id']);
            } else {
                $allowed = $input['reports'];
                if (! isset($input['daily_documents'])) {
                    $input['work_inventory'] = WorkReportWeeklyWork::build($allowed);
                }
                $input['analysis_stage'] = 'employee_review';
                if ($weekly || $focused) {
                    $input['source_scope'] = $this->coversEmployeeSources($run->snapshot, $input['employee_id'], $allowed) ? 'complete' : 'partial';
                }
                unset($input['reports']);
                $input = WorkReportAnalysisIdentity::input($input);
            }
            // Rebind current facts from the immutable snapshot; input text cannot override them.
            $input = [...$input, ...WorkReportSalesContext::fields($run->snapshot, $run->analysis_config,
                str_starts_with($unit->unit_key, 'employee:') ? (int) $input['employee_id'] : null)];
            $input = WorkReportEvidence::prepare($input, $allowed);
            $summaryUnit = str_starts_with($unit->unit_key, 'summary');
            $limit = $summaryUnit ? WorkReportExecutionPolicy::summaryInputLimit($run->analysis_config)
                : (int) $run->analysis_config['unit_input_bytes'];
            if (strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > $limit) {
                throw new AiGatewayException('AI_REDUCE_SCOPE', 'Summary exceeds operational limit; reduce scope.');
            }
            // Exact cache hits are free and must be readable even when no budget
            // remains for fresh calls. Domain validation/evidence binding still run.
            $response = $run->analysis_config['driver'] === 'openai' ? $this->provider->cached($run, $unit, $input) : null;
            if ($response === null) {
                if ($unit->attempts > $run->analysis_config['unit_attempts']) {
                    throw new AiGatewayException('AI_ATTEMPTS_EXHAUSTED', 'Content attempts have been exhausted.', noExecution: true);
                }
                $runReservation = $this->reserveBudget($run, $unit->unit_key, $summaryUnit);
                WorkReportAnalysis::query()->whereKey($run->id)->whereIn('status', ['pending', 'running'])->update(['status' => 'running']);
                $stage = 'provider';
                $response = $this->provider->analyze($run, $unit, $input);
                if (($response['cached'] ?? false) && $runReservation > 0) {
                    $this->refundReservation((int) $run->id, $runReservation);
                    $runReservation = 0;
                }
            }
            $stage = 'bind_evidence';
            if ($management) {
                if (array_keys($response['result']) !== ['recommendations']) {
                    throw new WorkReportOutputException('unexpected_or_missing_fields', 'management');
                }
                // Reuse the normal claim, decision, length and evidence checks.
                $response['result'] += array_fill_keys(['work_groups', 'quantity_observations', ...WorkReportAnalysisOutput::SECTIONS], []);
            } elseif (isset($run->analysis_config['management']) && ($response['result']['recommendations'] ?? []) !== []) {
                throw new WorkReportOutputException('recommendations_reserved_for_management', 'recommendations');
            }
            $response['result'] = WorkReportEvidence::bind($response['result'], $allowed, $input);
            $stage = 'validate_output';
            WorkReportAnalysisOutput::validate($response['result'], $allowed, true, conciseWeekly: WorkReportAnalysisOutput::conciseDecisions($run->analysis_config, (int) $run->days));
            if ($summaryUnit && ($response['result']['work_groups'] ?? []) !== []) {
                throw new WorkReportOutputException('summary_work_groups_must_be_empty', 'work_groups');
            }
            if (! $summaryUnit) {
                $stage = 'validate_inventory';
                WorkReportGroupedWork::validate($response['result']['work_groups'] ?? null, $allowed);
            }
            if (($summaryUnit || isset($input['daily_documents'])) && ($response['result']['quantity_observations'] ?? []) !== []) {
                throw new WorkReportEvidenceException('quantity_not_allowed_at_stage', 'quantity_observations');
            }
            $stage = 'validate_quantities';
            $quantities = $summaryUnit ? [] : WorkReportWorkTotals::normalize(isset($input['daily_documents'])
                ? array_merge(...array_column($unit->input['daily_documents'], 'observations'))
                : ($response['result']['quantity_observations'] ?? []), $allowed);
            $response['result']['quantity_observations'] = $quantities;
            $response['result']['work_totals'] = WorkReportWorkTotals::totals($quantities);
            // A fenced lease prevents a response from an interrupted worker overwriting its replacement.
            DB::transaction(function () use ($unit, $token, $response): void {
                $locked = WorkReportAnalysisUnit::query()->whereKey($unit->id)->where('status', 'running')
                    ->where('lease_token', $token)->lockForUpdate()->first();
                if ($locked !== null) {
                    $locked->update([
                        'status' => 'completed', 'result' => $response['result'], 'error_code' => null,
                        'input' => ($response['cached'] ?? false) ? [...$locked->input, '_reused_from_usage_record_id' => $response['usage_record_id']] : $locked->input,
                        'ai_usage_record_id' => $response['usage_record_id'],
                        'input_tokens' => $locked->attempts > 1 ? null : $response['input_tokens'],
                        'output_tokens' => $locked->attempts > 1 ? null : $response['output_tokens'],
                        'cost_microusd' => $locked->attempts > 1 ? null : $response['cost_microusd'],
                        'leased_until' => null,
                    ]);
                }
            });
        } catch (Throwable $exception) {
            $code = $exception instanceof AiGatewayException ? $exception->errorCode
                : (in_array($exception->getMessage(), ['AI_INVALID_SCHEMA', 'AI_INVALID_EVIDENCE', 'AI_INCOMPLETE_INVENTORY'], true) ? $exception->getMessage() : 'AI_UNIT_FAILED');
            if (($response['usage_record_id'] ?? null) !== null) {
                (new OpenAiGateway)->rejectCompletedResult($response['usage_record_id'], $code);
            }
            $noExecution = WorkReportBudgetPolicy::noExecution($code)
                || ($exception instanceof AiGatewayException && $exception->noExecution);
            DB::transaction(function () use ($run, $unit, $token, $code, $runReservation, $noExecution): void {
                $lockedRun = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($run->id);
                $lockedUnit = WorkReportAnalysisUnit::query()->whereKey($unit->id)->where('status', 'running')
                    ->where('lease_token', $token)->lockForUpdate()->first();
                if ($lockedUnit === null) {
                    return;
                }
                $wait = $code === 'AI_DUPLICATE_IN_PROGRESS' && ! $this->analyses->synchronousQueue();
                $changes = ['status' => $wait ? 'pending' : 'failed', 'error_code' => $wait ? null : $code, 'leased_until' => null];
                if ($noExecution) {
                    // Only a proven rejection before model execution can refund an attempt.
                    // Timeouts, 5xx and validation errors retain their conservative accounting.
                    $changes['attempts'] = max(0, (int) $lockedUnit->attempts - 1);
                    $lockedRun->update(['reserved_cost_microusd' => max(0,
                        (int) $lockedRun->reserved_cost_microusd - $runReservation)]);
                }
                $lockedUnit->update($changes);
                if ($wait) {
                    DB::afterCommit(fn () => $this->analyses->dispatchUnit((int) $lockedUnit->id, 15));
                }
            });
            if ($code === 'AI_DUPLICATE_IN_PROGRESS') {
                if ($this->analyses->synchronousQueue()) {
                    $this->settle((int) $run->id);
                }

                return;
            }
            // No report/provider payload or exception message enters application logs.
            Log::warning('Work report AI unit failed', ['analysis_id' => $run->id, 'unit_id' => $unit->id, 'error_code' => $code,
                'validation_stage' => $stage,
                'usage_record_id' => $response['usage_record_id'] ?? null,
                ...($exception instanceof WorkReportOutputException ? ['output_reason' => $exception->reason, 'output_location' => $exception->location] : []),
                ...($exception instanceof WorkReportEvidenceException ? ['evidence_reason' => $exception->reason, 'evidence_location' => $exception->location] : []),
            ]);
        }
        $this->settle((int) $run->id);
    }

    private function refundReservation(int $runId, int $amount): void
    {
        DB::transaction(function () use ($runId, $amount): void {
            $run = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($runId);
            $run->update(['reserved_cost_microusd' => max(0, (int) $run->reserved_cost_microusd - $amount)]);
        });
    }

    private function reserveBudget(WorkReportAnalysis $run, string $unitKey, bool $summary): int
    {
        $config = WorkReportModelRouting::forUnit($run->analysis_config, $unitKey);
        if ($config['driver'] === 'fake') {
            return 0;
        }
        $settings = WorkReportBudgetPolicy::gateway($config);
        if ($config['max_run_budget_usd'] <= 0) {
            throw new AiGatewayException('AI_RUN_BUDGET_EXCEEDED', 'Run budget is disabled.');
        }
        if (! (new OpenAiGateway([...$settings, 'api_key' => config('work_report_ai.gateway.api_key')]))->isConfigured()) {
            throw new AiGatewayException('AI_NOT_CONFIGURED', 'Feature Gateway configuration is incomplete.');
        }
        $reserve = WorkReportBudgetPolicy::reservation($config, $summary);
        DB::transaction(function () use ($run, $config, $reserve): void {
            $locked = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($run->id);
            if ($reserve < 1 || $locked->reserved_cost_microusd + $reserve > (int) round($config['max_run_budget_usd'] * 1_000_000)) {
                throw new AiGatewayException('AI_RUN_BUDGET_EXCEEDED', 'Run budget exceeded. Reduce scope.');
            }
            // Retain all reservations, including failed/ambiguous attempts and summary retries.
            $locked->increment('reserved_cost_microusd', $reserve);
        });

        return $reserve;
    }

    private function summaryParts(WorkReportAnalysis $run, Collection $parts): array
    {
        $snapshot = $run->snapshot;
        $people = array_column($snapshot['employees'], 'name', 'employee_id');
        $weekly = (int) $run->days === 7;
        $checkCoverage = $weekly || WorkReportAnalysisOutput::isFocused($run->analysis_config);
        $quantities = $reports = [];
        foreach ($parts as $part) {
            $id = $part->input['employee_id'];
            $quantities[$id] ??= [];
            array_push($quantities[$id], ...($part->result['quantity_observations'] ?? []));
            if ($checkCoverage) {
                $reports[$id] ??= [];
                array_push($reports[$id], ...$part->input['reports']);
            }
        }
        $failed = $run->units()->where('unit_key', 'like', 'employee:%')->where('status', 'failed')->get()
            ->map(fn ($u) => $u->input['employee_id'])->all();
        $complete = [];
        foreach (array_keys($quantities) as $id) {
            $complete[$id] = ! in_array($id, $failed, true)
                && (! $checkCoverage || $this->coversEmployeeSources($snapshot, $id, $reports[$id]));
        }
        $seen = [];

        return $parts->map(function ($unit) use ($people, $quantities, $complete, &$seen): array {
            $id = $unit->input['employee_id'];
            $totals = isset($seen[$id]) ? [] : WorkReportWorkTotals::totals($quantities[$id]);
            $seen[$id] = true;

            return ['id' => (int) $unit->id, 'result' => WorkReportEvidence::prepare([
                ...array_intersect_key($unit->result, array_flip(WorkReportAnalysisOutput::SECTIONS)),
                'employee_id' => $id, 'employee_name' => $people[$id] ?? null, 'employee_complete' => $complete[$id],
                'work_groups' => $unit->result['work_groups'] ?? [],
                'work_inventory' => isset($unit->input['daily_documents']) ? [] : WorkReportWeeklyWork::build($unit->input['reports']),
                'work_totals' => array_map(fn ($t) => array_diff_key($t, ['entries' => true]), $totals),
            ], $unit->input['reports'])];
        })->values()->all();
    }

    /** A single daily report may itself be spread across employee units. */
    private function coversEmployeeSources(array $snapshot, int $employeeId, array $reports): bool
    {
        $items = [];
        foreach ($reports as $report) {
            foreach ($report['items'] as $item) {
                $items[$report['report_id']][$item['item_id']] = true;
            }
        }
        $matched = false;
        $missing = array_flip($snapshot['daily_coverage']['missing_report_ids'] ?? []);
        foreach ($snapshot['reports'] as $source) {
            if ($source['employee_id'] !== $employeeId) {
                continue;
            }
            if (isset($missing[$source['report_id']])) {
                return false;
            }
            foreach ($source['items'] as $item) {
                if (! isset($items[$source['report_id']][$item['item_id']])) {
                    return false;
                }
                $matched = true;
            }
        }

        return $matched;
    }

    public function settle(int $runId): void
    {
        DB::transaction(function () use ($runId): void {
            $run = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($runId);
            $units = $run->units()->get();
            $leaves = $units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'));
            if ($leaves->contains(fn ($u) => in_array($u->status, ['pending', 'running'], true))) {
                return;
            }
            $summary = $units->firstWhere('unit_key', 'summary');
            if ($summary->status === 'waiting') {
                if (in_array($run->analysis_config['summary_strategy'] ?? null, ['batched-v1', 'batched-v2'], true)) {
                    try {
                        $plans = (new WorkReportSummaryBatches)->plan(
                            $this->summaryParts($run, $leaves->where('status', 'completed')),
                            $run->snapshot['period'], $run->revisionRecord?->review_feedback,
                            $leaves->where('status', 'failed')->count(),
                            WorkReportExecutionPolicy::summaryInputLimit($run->analysis_config),
                            max(1, (int) $run->analysis_config['summary_parts_per_batch']),
                            WorkReportSalesContext::fields($run->snapshot, $run->analysis_config),
                        );
                        if (! WorkReportExecutionPolicy::unitsFit($run->analysis_config, $leaves->count(), count($plans))) {
                            throw new AiGatewayException('AI_REDUCE_SCOPE', 'Too many summary batches.');
                        }
                        if (count($plans) > 1) {
                            $hash = substr(WorkReportSnapshot::hash($plans), 0, 16);
                            $ids = [];
                            foreach ($plans as $index => $plan) {
                                $batch = $run->units()->createOrFirst(['unit_key' => 'summary:batch:'.$hash.':'.$index],
                                    ['input' => [...$plan['input'], '_source_unit_ids' => $plan['source_unit_ids']]]);
                                $ids[] = $batch->id;
                            }
                            $summary->update(['input' => ['_batch_ids' => $ids], 'result' => null]);
                            DB::afterCommit(fn () => $this->analyses->dispatchPending($run));

                            // Reuse successful batches; only failed batches consume another provider call.
                            $batches = $run->units()->whereIn('id', $ids)->get();
                            if ($batches->contains(fn ($u) => in_array($u->status, ['pending', 'running'], true))) {
                                return;
                            }
                            $done = $batches->where('status', 'completed');
                            if (($run->analysis_config['summary_strategy'] ?? null) === 'batched-v2'
                                && $done->count() === $batches->count() && $done->isNotEmpty()) {
                                // One final review can identify links and priorities across batch boundaries.
                                // Full evidence remains intact; the normal input/budget guards apply again.
                                $summary->update(['status' => 'pending', 'result' => null, 'error_code' => null,
                                    'input' => ['_batch_ids' => $ids, '_consolidate' => true]]);
                                DB::afterCommit(fn () => $this->analyses->dispatchPending($run));

                                return;
                            }
                            $summary->update(['status' => $done->isEmpty() ? 'failed' : 'completed',
                                'result' => $done->isEmpty() ? null : (new WorkReportSummaryBatches)->merge($done->pluck('result')->all()),
                                'error_code' => $done->isEmpty() ? 'AI_NO_VALID_PARTS' : null,
                                'input_tokens' => 0, 'output_tokens' => 0, 'cost_microusd' => 0]);
                            $units = $run->units()->get();
                        } else {
                            $summary->update(['status' => 'pending', 'input' => [], 'result' => null]);
                            DB::afterCommit(fn () => $this->analyses->dispatchPending($run));

                            return;
                        }
                    } catch (AiGatewayException $exception) {
                        $summary->update(['status' => 'failed', 'error_code' => $exception->errorCode]);
                        $units = $run->units()->get();
                    }
                } else {
                    $summary->update(['status' => 'pending']);
                    DB::afterCommit(fn () => $this->analyses->dispatchPending($run));

                    return;
                }
            }
            if (in_array($summary->status, ['pending', 'running'], true)) {
                return;
            }
            $units = $this->analyses->activeUnits($run, $units);
            $result = $summary->status === 'completed' ? $summary->result : null;
            if (isset($run->analysis_config['management']) && $result !== null
                && ! ($summary->input['_employee_recovery_pending'] ?? false)
                && ! $units->contains(fn ($u) => $u->unit_key !== WorkReportModelRouting::MANAGEMENT && $u->status !== 'completed')) {
                // Allocate once under the run lock. A failed decision may be retried
                // independently of the already validated and billed daily summary.
                $management = $units->firstWhere('unit_key', WorkReportModelRouting::MANAGEMENT);
                if ($management === null) {
                    $management = $run->units()->create([
                        'unit_key' => WorkReportModelRouting::MANAGEMENT,
                        'input' => WorkReportManagementContract::input($result, $summary->input),
                    ]);
                    DB::afterCommit(fn () => $this->analyses->dispatchUnit((int) $management->id));

                    return;
                }
                if (in_array($management->status, ['pending', 'running'], true)) {
                    return;
                }
                if ($management->status === 'completed') {
                    $result['recommendations'] = $management->result['recommendations'];
                }
            }
            $completed = $units->where('status', 'completed')->count();
            $run->update([
                'status' => $completed === $units->count() && ! ($summary->input['_employee_recovery_pending'] ?? false) ? 'completed' : ($completed > 0 ? 'partial' : 'failed'),
                'result' => $result,
                'completed_at' => now(),
            ]);
        });
    }

    public function recover(): int
    {
        $stale = WorkReportAnalysisUnit::query()->where('status', 'running')->where('leased_until', '<', now())->get();
        foreach ($stale as $unit) {
            WorkReportAnalysisUnit::query()->whereKey($unit->id)->where('status', 'running')->where('lease_token', $unit->lease_token)
                ->update(['status' => 'failed', 'error_code' => 'AI_OUTCOME_UNKNOWN', 'lease_token' => null, 'leased_until' => null]);
            $this->settle((int) $unit->work_report_analysis_id);
        }
        // Re-enqueue committed pending work after a process died before dispatch. Atomic claim deduplicates deliveries.
        foreach (WorkReportAnalysis::query()->whereIn('status', ['pending', 'running'])->get() as $run) {
            $this->settle((int) $run->id);
            $this->analyses->dispatchPending($run);
        }

        return $stale->count();
    }
}
