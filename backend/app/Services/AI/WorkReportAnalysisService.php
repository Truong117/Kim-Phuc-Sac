<?php

namespace App\Services\AI;

use App\Jobs\GenerateWorkReportAnalysis;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Models\WorkReportAnalysisUnit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class WorkReportAnalysisService
{
    public function __construct(private readonly WorkReportSnapshot $sources) {}

    public function settings(int $days = 1): array
    {
        $settings = WorkReportModelRouting::resolve(config('work_report_ai'), $days);
        unset($settings['gateway']['api_key'], $settings['enabled'], $settings['queue_connection']);
        $settings['unit_attempts'] = min(3, max(1, (int) $settings['unit_attempts']));
        foreach (['employee_output_tokens', 'summary_output_tokens'] as $key) {
            $settings[$key] = min(32000, max(1, (int) $settings[$key]));
        }
        $settings['grouped_work_version'] = WorkReportGroupedWork::VERSION;
        $settings['prompt_version'] = WorkReportAnalysisOutput::VERSION;
        $settings['schema_version'] = WorkReportAnalysisOutput::SCHEMA_VERSION;
        $settings['weekly_summary_version'] = WorkReportAnalysisOutput::WEEKLY_SUMMARY_VERSION;
        $settings['instructions_hash'] = hash('sha256', WorkReportAnalysisOutput::instructions());
        $settings['schema_hash'] = WorkReportSnapshot::hash(WorkReportAnalysisOutput::schema());

        $settings = [...$settings, ...WorkReportSummaryContract::settings()];

        return $settings;
    }

    public function preview(User $viewer, string $end, int $days, ?int $department): array
    {
        $capture = $this->sources->capture($viewer, $end, $days, $department);
        $snapshot = $capture['snapshot'];
        $scopeHash = WorkReportSnapshot::hash($snapshot['scope']);
        $query = WorkReportAnalysis::query()->where('organization_id', $snapshot['scope']['organization_id'])
            ->where('scope_hash', $scopeHash)->where('end_date', $end)->where('days', $days)
            ->where('department_id', $department);
        $latest = (clone $query)->latest('id')->first();
        $run = (clone $query)->whereIn('status', ['completed', 'partial'])->latest('id')->first() ?? $latest;
        $inventories = $this->employeeInventories($snapshot);
        $sales = ReportedSalesTotals::calculate($snapshot['reports'], $snapshot['period']);

        return [
            'enabled' => (bool) config('work_report_ai.enabled'),
            'mode' => config('work_report_ai.driver'), 'period' => $snapshot['period'],
            'departments' => $this->sources->departments($viewer),
            'max_days_back' => (int) config('work_report_ai.max_days_back'),
            'work_counts' => $snapshot['work_counts'],
            'sales_metrics' => $sales['total'],
            'employees' => array_map(fn ($e) => [...$e, 'work_inventory' => $inventories[$e['employee_id']] ?? [],
                'sales_metrics' => $sales['employees'][$e['employee_id']] ?? ReportedSalesTotals::calculate([], $snapshot['period'])['total']], $snapshot['employees']),
            'daily_coverage' => $snapshot['daily_coverage'] ?? null,
            'source_reports' => $this->sourcePayloads($snapshot),
            'run' => $run === null ? null : $this->payload($viewer, $this->show($viewer, (int) $run->id), $capture['source_hash']),
            'latest_attempt' => $latest !== null && $latest->id !== $run?->id
                ? ['id' => $this->show($viewer, (int) $latest->id)->id, 'status' => $latest->status] : null,
        ];
    }

    public function request(User $viewer, string $end, int $days, ?int $department): WorkReportAnalysis
    {
        $this->sources->membership($viewer);
        $this->ensureEnabled();
        $capture = $this->sources->capture($viewer, $end, $days, $department);
        $snapshot = $capture['snapshot'];
        if ($snapshot['reports'] === []) {
            throw ValidationException::withMessages(['end_date' => 'Không có báo cáo đã khóa trong kỳ và phạm vi đã chọn. Bản nháp không được đưa vào AI.']);
        }
        $settings = $this->settings($days);
        WorkReportModelRouting::validateNewRun($settings);
        $inputs = $this->inputsFor($snapshot, $settings);
        $key = WorkReportSnapshot::hash([$snapshot['scope'], $snapshot['period'], $department, $capture['source_hash'], WorkReportBudgetPolicy::contentSettings($settings)]);
        $run = DB::transaction(function () use ($viewer, $snapshot, $capture, $settings, $inputs, $key, $department, $end, $days): WorkReportAnalysis {
            DB::table('organizations')->where('id', $snapshot['scope']['organization_id'])->lockForUpdate()->firstOrFail();
            $equivalent = $this->equivalent($viewer, $snapshot, $capture['source_hash'], $department, $settings, null);
            if ($equivalent !== null) {
                return $equivalent;
            }
            $run = WorkReportAnalysis::query()->createOrFirst(['cache_key' => $key], [
                'organization_id' => $snapshot['scope']['organization_id'], 'requested_by_user_id' => $viewer->id,
                'scope_hash' => WorkReportSnapshot::hash($snapshot['scope']), 'source_hash' => $capture['source_hash'],
                'start_date' => $snapshot['period']['start_date'], 'end_date' => $end, 'days' => $days,
                'department_id' => $department, 'snapshot' => $snapshot, 'analysis_config' => $settings,
                'captured_at' => $capture['captured_at'], 'status' => 'pending',
            ]);
            if ($run->wasRecentlyCreated) {
                $this->initializeUnits($run, $inputs, $this->reusableInputs($viewer, $run, $inputs));
            }

            return $run;
        });

        return $run->refresh();
    }

    public function initializeUnits(WorkReportAnalysis $run, array $inputs, array $reused = []): void
    {
        $history = $this->inputHistory($run, $inputs);
        foreach ($inputs as $index => $input) {
            $source = $reused[$index] ?? null;
            $prior = $source === null ? ($history[$index] ?? null) : null;
            if ($prior !== null) {
                $input = [...$input, '_previous_attempts' => $prior['attempts'], '_previous_unit_id' => $prior['unit_id']];
            }
            $run->units()->create(['unit_key' => 'employee:'.$input['employee_id'].':'.$index,
                'input' => $source === null ? $input : [...$input, '_reused_from_unit_id' => $source->id],
                ...($prior === null ? [] : ['attempts' => min(255, $prior['attempts']),
                    ...($prior['uncertain'] ? ['status' => 'failed', 'error_code' => 'AI_OUTCOME_REVIEW_REQUIRED'] : [])]),
                ...($source === null ? [] : ['status' => 'completed', 'result' => $source->result,
                    'ai_usage_record_id' => $source->ai_usage_record_id,
                    'input_tokens' => 0, 'output_tokens' => 0, 'cost_microusd' => 0])]);
        }
        $run->units()->create(['unit_key' => 'summary', 'status' => 'waiting', 'input' => []]);
        DB::afterCommit(function () use ($run, $reused): void {
            $this->dispatchPending($run);
            if ($reused !== [] || ! $run->units()->where('unit_key', 'like', 'employee:%')->where('status', 'pending')->exists()) {
                app(WorkReportAnalysisWorker::class)->settle((int) $run->id);
            }
        });
    }

    /** Caller holds the organization's allocation lock; no provider runs in this transaction. */
    public function equivalent(User $viewer, array $snapshot, string $sourceHash, ?int $department, array $settings, ?string $feedback, ?Collection $preserved = null): ?WorkReportAnalysis
    {
        $contract = WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($settings));
        $candidates = WorkReportAnalysis::query()->where('organization_id', $snapshot['scope']['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($snapshot['scope']))->where('source_hash', $sourceHash)
            ->where('end_date', $snapshot['period']['end_date'])->where('days', $snapshot['period']['days'])
            ->where('department_id', $department)->with('revisionRecord')
            ->orderByRaw("CASE WHEN status = 'completed' THEN 0 WHEN status IN ('pending', 'running') THEN 1 ELSE 2 END")
            ->latest('id')->get()->sortBy(fn ($candidate) => [
                $candidate->status === 'completed' ? 0 : (in_array($candidate->status, ['pending', 'running'], true) ? 1 : 2),
                $candidate->revisionRecord === null ? 0 : 1, -(int) $candidate->id,
            ]);
        foreach ($candidates as $candidate) {
            if ($contract !== WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($candidate->analysis_config))
                || WorkReportAnalysisIdentity::feedback($candidate->revisionRecord?->review_feedback) !== WorkReportAnalysisIdentity::feedback($feedback)) {
                continue;
            }
            if ($preserved === null) {
                if (! WorkReportAnalysisIdentity::full($candidate)) {
                    continue;
                }
            } else {
                $leaves = $candidate->units()->where('unit_key', 'like', 'employee:%')->get();
                if ($leaves->isEmpty() || $leaves->contains(fn ($u) => $u->status !== 'completed')
                    || WorkReportAnalysisIdentity::employees($leaves) !== WorkReportAnalysisIdentity::employees($preserved)) {
                    continue;
                }
            }

            return $this->show($viewer, (int) $candidate->id);
        }

        return null;
    }

    /** Reuse exact, validated inputs under the same contract, preferring recent results. */
    public function reusableInputs(User $viewer, WorkReportAnalysis $run, array $inputs): array
    {
        $previousRuns = WorkReportAnalysis::query()->where('organization_id', $run->organization_id)
            ->where('scope_hash', $run->scope_hash)->where('end_date', $run->end_date->toDateString())
            ->where('days', $run->days)->where('department_id', $run->department_id)
            ->where('id', '<', $run->id)->latest('id')->get();
        $candidates = [];
        $wanted = array_fill_keys(array_map(fn ($input) => WorkReportSnapshot::hash($input), $inputs), true);
        foreach ($previousRuns as $previous) {
            if ($this->reuseContractHash($previous->analysis_config) !== $this->reuseContractHash($run->analysis_config)) {
                continue;
            }
            try {
                $previous = $this->show($viewer, (int) $previous->id);
            } catch (NotFoundHttpException|ModelNotFoundException) {
                continue;
            }
            foreach ($previous->units()->where('unit_key', 'like', 'employee:%')->where('status', 'completed')->get() as $unit) {
                $input = $unit->input;
                $input = WorkReportAnalysisIdentity::input($input);
                $hash = WorkReportSnapshot::hash($input);
                if (! isset($wanted[$hash]) || isset($candidates[$hash])) {
                    continue;
                }
                try {
                    WorkReportAnalysisOutput::validate($unit->result, $input['reports'], true, conciseWeekly: WorkReportAnalysisOutput::conciseDecisions($previous->analysis_config, (int) $previous->days));
                    WorkReportGroupedWork::validate($unit->result['work_groups'] ?? null, $input['reports']);
                    $candidates[$hash] = $unit;
                } catch (\RuntimeException) {
                    continue;
                }
            }
            if (count($candidates) === count($wanted)) {
                break;
            }
        }
        $reused = [];
        foreach ($inputs as $index => $input) {
            $candidate = $candidates[WorkReportSnapshot::hash($input)] ?? null;
            if ($candidate !== null) {
                $reused[$index] = $candidate;
            }
        }

        return $reused;
    }

    /** Carry paid/ambiguous legacy attempts across new runs, without counting copied history twice. */
    private function inputHistory(WorkReportAnalysis $run, array $inputs): array
    {
        $previousRuns = WorkReportAnalysis::query()->where('organization_id', $run->organization_id)
            ->where('scope_hash', $run->scope_hash)->where('end_date', $run->end_date->toDateString())
            ->where('days', $run->days)->where('department_id', $run->department_id)
            ->where('id', '<', $run->id)->latest('id')->get();
        $history = [];
        foreach ($previousRuns as $previous) {
            if ($this->reuseContractHash($previous->analysis_config) !== $this->reuseContractHash($run->analysis_config)) {
                continue;
            }
            foreach ($previous->units()->where('unit_key', 'like', 'employee:%')->where('status', '!=', 'completed')->get() as $unit) {
                $original = $unit->input;
                $hash = WorkReportSnapshot::hash(WorkReportAnalysisIdentity::input($original));
                $record = $history[$hash] ?? ['attempts' => 0, 'unit_id' => $unit->id, 'uncertain' => false];
                $record['attempts'] += max(0, (int) $unit->attempts - (int) ($original['_previous_attempts'] ?? 0));
                $record['uncertain'] = $record['uncertain'] || WorkReportBudgetPolicy::uncertain($unit->error_code);
                // Keep the nearest ancestor so pending/running work is followed, never duplicated.
                $history[$hash] = $record;
            }
        }
        $result = [];
        foreach ($inputs as $index => $input) {
            $prior = $history[WorkReportSnapshot::hash(WorkReportAnalysisIdentity::input($input))] ?? null;
            if ($prior !== null) {
                $result[$index] = $prior;
            }
        }

        return $result;
    }

    private function reuseContractHash(array $settings): string
    {
        // Output caps affect generation capacity, not already validated content.
        // Monthly policy does not alter content. Model, prices, source and privacy still match.
        $settings = WorkReportBudgetPolicy::contentSettings($settings);
        unset($settings['employee_output_tokens'], $settings['summary_output_tokens'],
            $settings['summary_contract_version'], $settings['summary_schema_hash'], $settings['summary_instructions_hash']);

        return WorkReportSnapshot::hash($settings);
    }

    private function retryableUnit(WorkReportAnalysis $run, WorkReportAnalysisUnit $unit): bool
    {
        if (isset($unit->input['_interrupted_retry']) || $unit->status !== 'failed' || $unit->attempts >= $run->analysis_config['unit_attempts']
            || WorkReportBudgetPolicy::blocksRetry($unit->error_code)
            || in_array($unit->error_code, ['AI_OUTPUT_TRUNCATED', 'AI_NO_VALID_PARTS'], true)
            || ($unit->unit_key === 'summary' && isset($unit->input['_batch_ids']) && ! ($unit->input['_consolidate'] ?? false))) {
            return false;
        }
        // Legacy incomplete rows did not distinguish truncation. A higher current
        // cap needs a new run; retry must never silently change the saved limit.
        $summary = str_starts_with($unit->unit_key, 'summary');

        return $unit->error_code !== 'AI_INCOMPLETE'
            || WorkReportExecutionPolicy::outputTokens($this->settings((int) $run->days), $summary)
                <= WorkReportExecutionPolicy::outputTokens($run->analysis_config, $summary);
    }

    public function activeUnits(WorkReportAnalysis $run, ?Collection $units = null): Collection
    {
        $units ??= $run->units;
        $ids = $units->firstWhere('unit_key', 'summary')?->input['_batch_ids'] ?? [];

        return $units->filter(fn ($u) => ! str_starts_with($u->unit_key, 'summary:batch:') || in_array($u->id, $ids, true));
    }

    public function canReuseEmployees(WorkReportAnalysis $run): bool
    {
        $settings = $this->settings((int) $run->days);
        $units = $run->units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'));

        return in_array($run->status, ['completed', 'partial'], true)
            && WorkReportAnalysisOutput::canExecute($run->analysis_config)
            && ($run->analysis_config['prompt_version'] ?? null) === $settings['prompt_version']
            && ($run->analysis_config['instructions_hash'] ?? null) === $settings['instructions_hash']
            && ($run->analysis_config['daily_instructions_hash'] ?? null) === ($settings['daily_instructions_hash'] ?? null)
            && $run->analysis_config['driver'] === $settings['driver']
            && ($settings['driver'] === 'fake' || $run->analysis_config['gateway']['model'] === $settings['gateway']['model'])
            && $units->isNotEmpty() && $units->every(fn ($u) => $u->status === 'completed');
    }

    public function inputsFor(array $snapshot, array $settings, ?string $feedback = null): array
    {
        if (count($snapshot['reports']) > (int) $settings['max_reports']
            || strlen(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > (int) $settings['max_snapshot_bytes']) {
            $this->limitError();
        }
        if ($settings['use_daily_documents'] ?? false) {
            return $this->withSocialMetrics(WorkReportDailyDocuments::inputs($snapshot, $settings, $feedback), $snapshot, $settings);
        }
        $contexts = WorkReportSalesContext::employees($snapshot, $settings);
        $groups = [];
        // Size the exact inventory the reviewer will receive, including its metadata.
        $limit = min(24000, max(2000, (int) $settings['unit_input_bytes']));
        $bytes = fn (array $reports, int $id): int => strlen(json_encode([
            'employee_id' => $id, 'period' => $snapshot['period'], 'work_inventory' => WorkReportWeeklyWork::build($reports),
            'review_feedback' => $feedback, 'analysis_stage' => 'employee_review',
            ...((int) $snapshot['period']['days'] === 7 || WorkReportAnalysisOutput::isFocused($settings) ? ['source_scope' => 'complete'] : []),
            ...($contexts[$id] ?? []),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        foreach ($snapshot['reports'] as $report) {
            foreach ($report['items'] as $item) {
                $id = $report['employee_id'];
                $entry = ['report_id' => $report['report_id'], 'date' => $report['date'], 'items' => [$item]];
                $last = count($groups[$id] ?? []) - 1;
                if ($last < 0 || $bytes([...$groups[$id][$last], $entry], (int) $id) > $limit) {
                    $groups[$id][] = [];
                    $last++;
                }
                if ($bytes([$entry], (int) $id) > $limit) {
                    $this->limitError();
                }
                $groups[$id][$last][] = $entry;
            }
        }
        $inputs = [];
        foreach ($groups as $id => $chunks) {
            foreach ($chunks as $reports) {
                $inputs[] = ['employee_id' => (int) $id, 'period' => $snapshot['period'], 'reports' => $reports, 'review_feedback' => $feedback, ...($contexts[$id] ?? [])];
            }
        }
        if ($inputs === [] || ! WorkReportExecutionPolicy::unitsFit($settings, count($inputs))) {
            $this->limitError();
        }

        return $this->withSocialMetrics($inputs, $snapshot, $settings);
    }

    private function withSocialMetrics(array $inputs, array $snapshot, array $settings): array
    {
        if (empty($snapshot['social_metrics'])) {
            return $inputs;
        }
        foreach ($inputs as &$input) {
            $itemIds = array_merge([], ...array_map(fn ($report) => array_column($report['items'], 'item_id'), $input['reports']));
            $metrics = [];
            foreach ($snapshot['social_metrics'] ?? [] as $row) {
                $ids = array_values(array_intersect($row['item_ids'], $itemIds));
                if ($ids !== []) {
                    $metrics[] = [...$row, 'item_ids' => $ids, 'report_ids' => array_values(array_intersect($row['report_ids'], array_column($input['reports'], 'report_id')))];
                }
            }
            if ($metrics !== []) {
                $input['social_metrics'] = $metrics;
                $input['social_metrics_policy'] = 'Numbers are database-derived observations. Delta is net change only between observed_from and observed_to, not a full-period event count. Null means unavailable. Negative delta can be a provider correction. Deduplicate post_id across reports; do not assign exclusive employee credit or infer organic/paid causes.';
            }
            if (strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > (int) $settings['unit_input_bytes']) {
                $this->limitError();
            }
        }

        return $inputs;
    }

    private function limitError(): never
    {
        throw ValidationException::withMessages(['scope' => 'Vượt giới hạn xử lý. Hãy giảm kỳ hoặc chọn phòng ban. Chưa có lượt AI nào được tạo.']);
    }

    public function show(User $viewer, int $id): WorkReportAnalysis
    {
        $scope = $this->sources->scope($viewer);
        $run = WorkReportAnalysis::query()->where('organization_id', $scope['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($scope))->findOrFail($id);
        $ids = array_column($run->snapshot['reports'], 'report_id');
        if ($this->sources->scopedReports($viewer)->whereIn('daily_reports.id', $ids)->count() !== count($ids)) {
            throw new NotFoundHttpException;
        }

        return $run;
    }

    public function history(User $viewer): array
    {
        $scope = $this->sources->scope($viewer);

        return WorkReportAnalysis::query()->where('organization_id', $scope['organization_id'])
            ->where('scope_hash', WorkReportSnapshot::hash($scope))->latest('id')->limit(100)->get()
            ->filter(function ($run) use ($viewer) {
                try {
                    $this->show($viewer, (int) $run->id);

                    return true;
                } catch (NotFoundHttpException|ModelNotFoundException) {
                    return false;
                }
            })->map(fn ($run) => $this->payload($viewer, $run, includeContent: false))->values()->all();
    }

    public function payload(User $viewer, WorkReportAnalysis $run, ?string $currentHash = null, bool $includeContent = true): array
    {
        $snapshot = $run->snapshot;
        if ($currentHash === null) {
            // Historical ranges remain readable after the creation window has expired.
            try {
                $currentHash = $this->sources->capture($viewer, $run->end_date->toDateString(), (int) $run->days, $run->department_id)['source_hash'];
            } catch (ValidationException) {
                $currentHash = null;
            }
        }
        $sales = $includeContent ? ReportedSalesTotals::calculate($snapshot['reports'], $snapshot['period']) : null;
        $allUnits = $run->units;
        $inventories = $includeContent ? $this->employeeInventories($snapshot) : [];
        $units = $this->activeUnits($run, $allUnits);
        $terminal = $units->whereIn('status', ['completed', 'failed']);
        $employees = [];
        foreach ($snapshot['employees'] as $employee) {
            $parts = $units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'.$employee['employee_id'].':'));
            $done = $parts->where('status', 'completed');
            $failed = $parts->where('status', 'failed');
            $result = array_fill_keys(WorkReportAnalysisOutput::SECTIONS, []);
            $quantities = [];
            foreach ($done as $part) {
                array_push($quantities, ...($part->result['quantity_observations'] ?? []));
                foreach (WorkReportAnalysisOutput::SECTIONS as $field) {
                    $result[$field] = array_merge($result[$field], $part->result[$field]);
                }
            }
            $employees[] = [...$employee,
                ...($includeContent ? ['sales_metrics' => $sales['employees'][$employee['employee_id']] ?? ReportedSalesTotals::calculate([], $snapshot['period'])['total']] : []),
                'work_inventory' => $inventories[$employee['employee_id']] ?? [],
                'work_groups' => array_merge(...$done->map(fn ($u) => $u->result['work_groups'] ?? [])->values()->all()),
                'work_totals' => WorkReportWorkTotals::totals($quantities),
                'status' => $parts->isEmpty() ? 'no_data' : ($done->count() === $parts->count() ? 'completed' : ($terminal->count() === $units->count() ? ($done->isNotEmpty() ? 'partial' : 'failed') : 'running')),
                'completed_units' => $done->count(), 'total_units' => $parts->count(), 'failed_units' => $failed->count(),
                'source_report_ids' => array_column(array_values(array_filter($snapshot['reports'], fn ($r) => $r['employee_id'] === $employee['employee_id'])), 'report_id'),
                'result' => $includeContent && $done->isNotEmpty() ? $result : null,
            ];
        }

        $weekly = $includeContent && (int) $run->days === 7;
        $result = $includeContent ? $run->result : null;
        $weeklyFields = [];
        if ($weekly) {
            $employees = array_map(fn ($e) => WeeklyRevenuePresentation::employee($e, $snapshot['period']['end_date']), $employees);
            if (($run->analysis_config['weekly_summary_version'] ?? null) === WorkReportAnalysisOutput::WEEKLY_SUMMARY_VERSION) {
                $employees = array_map(fn ($e) => [...$e, 'weekly_figures' => WeeklyReportFigures::build(
                    $e['work_totals'], $e['weekly_revenue'] ?? null,
                )], $employees);
            }
        }
        if ($includeContent) {
            $weeklyFields['can_export_word'] = $this->sources->membership($viewer)->roles()
                ->whereIn('roles.code', ['ADMIN', 'EXECUTIVE_ASSISTANT'])->exists();
        }
        $revision = $run->revisionRecord;

        return [
            'id' => $run->id, 'status' => $run->status, 'period' => $snapshot['period'],
            'department_id' => $run->department_id, 'scope' => $snapshot['scope'], 'source_hash' => $run->source_hash,
            'source_changed' => $currentHash === null ? null : $run->source_hash !== $currentHash,
            'config_changed' => WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($run->analysis_config))
                !== WorkReportSnapshot::hash(WorkReportBudgetPolicy::contentSettings($this->settings((int) $run->days))),
            'requires_new_run' => ! WorkReportAnalysisOutput::canExecute($run->analysis_config),
            'captured_at' => $run->captured_at->toIso8601String(), 'completed_at' => $run->completed_at?->toIso8601String(),
            'requested_by_user_id' => $run->requested_by_user_id,
            'requested_by_name' => $run->requester?->name,
            'created_at' => $run->created_at->toIso8601String(),
            'revision' => ['number' => $revision?->revision_number ?? 1, 'root_id' => $revision?->root_analysis_id ?? $run->id,
                'parent_id' => $revision?->parent_analysis_id],
            'can_regenerate' => (bool) config('work_report_ai.enabled') && in_array($run->status, ['completed', 'partial'], true),
            'can_regenerate_summary' => (bool) config('work_report_ai.enabled') && $this->canReuseEmployees($run),
            'summary_needs_refresh' => (bool) ($units->firstWhere('unit_key', 'summary')?->input['_employee_recovery_pending'] ?? false),
            'interrupted_units' => $includeContent ? $units->filter(fn ($u) => WorkReportInterruptedRetry::eligible($run, $u))
                ->map(fn ($u) => ['id' => $u->id, 'employee_id' => $u->input['employee_id'],
                    'unit_key' => $u->unit_key])->values()->all() : [],
            'summary_parts' => count($units->firstWhere('unit_key', 'summary')?->input['_batch_ids'] ?? []),
            'reused_employee_units' => $units->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:')
                && (isset($u->input['_reused_from_unit_id']) || isset($u->input['_reused_from_usage_record_id'])))->count(),
            'provider' => $run->analysis_config['driver'], 'is_mock' => $run->analysis_config['driver'] === 'fake',
            'model' => $run->analysis_config['driver'] === 'fake' ? 'deterministic-v2' : $run->analysis_config['gateway']['model'],
            'management_model' => $run->analysis_config['driver'] === 'fake' ? 'deterministic-v2'
                : ($run->analysis_config['management']['model'] ?? $run->analysis_config['gateway']['model']),
            'prompt_version' => $run->analysis_config['prompt_version'], 'schema_version' => $run->analysis_config['schema_version'],
            'work_counts' => $snapshot['work_counts'], 'progress' => ['finished' => $terminal->count(), 'total' => $units->count()],
            'result' => $result, 'employees' => $includeContent ? $employees : [], ...$weeklyFields,
            ...($includeContent ? ['sales_metrics' => $sales['total']] : []),
            'daily_coverage' => $snapshot['daily_coverage'] ?? null,
            'source_reports' => $includeContent ? $this->sourcePayloads($snapshot) : [],
            'errors' => $units->where('status', 'failed')->map(fn ($u) => ['unit_key' => $u->unit_key, 'code' => $u->error_code,
                'max_output_tokens' => WorkReportExecutionPolicy::outputTokens($run->analysis_config, str_starts_with($u->unit_key, 'summary')),
            ])->values()->all(),
            'can_retry' => (bool) config('work_report_ai.enabled') && WorkReportAnalysisOutput::canExecute($run->analysis_config)
                && $units->contains(fn ($u) => $this->retryableUnit($run, $u)),
            'usage' => [
                'input_tokens' => $allUnits->contains(fn ($u) => $u->status !== 'completed' || $u->input_tokens === null) ? null : $allUnits->sum('input_tokens'),
                'output_tokens' => $allUnits->contains(fn ($u) => $u->status !== 'completed' || $u->output_tokens === null) ? null : $allUnits->sum('output_tokens'),
                'cost_microusd' => $allUnits->contains(fn ($u) => $u->cost_microusd === null) ? null : $allUnits->sum('cost_microusd'),
            ],
        ];
    }

    private function sourcePayloads(array $snapshot): array
    {
        $people = array_column($snapshot['employees'], null, 'employee_id');

        return array_map(fn ($r) => [
            'id' => $r['report_id'], 'employee_id' => $r['employee_id'], 'employee_name' => $people[$r['employee_id']]['name'],
            'department_name' => $r['department_name'], 'date' => $r['date'],
            'item_ids' => array_column($r['items'], 'item_id'),
        ], $snapshot['reports']);
    }

    private function employeeInventories(array $snapshot): array
    {
        $reports = [];
        foreach ($snapshot['reports'] as $report) {
            $reports[$report['employee_id']][] = $report;
        }

        return array_map(fn ($items) => WorkReportWeeklyWork::build($items), $reports);
    }

    public function retry(User $viewer, int $id): WorkReportAnalysis
    {
        $run = $this->show($viewer, $id);
        $this->ensureEnabled();
        DB::transaction(function () use ($run): void {
            $run = WorkReportAnalysis::query()->lockForUpdate()->findOrFail($run->id);
            if (! WorkReportAnalysisOutput::canExecute($run->analysis_config)) {
                throw ValidationException::withMessages(['analysis' => 'Không thể tiếp tục hoặc thử lại theo đúng quy chuẩn đã lưu. Kết quả cũ vẫn đọc được; hãy tạo một lượt phân tích mới.']);
            }
            $active = $this->activeUnits($run, $run->units()->get());
            $retryable = $active->filter(fn ($u) => $this->retryableUnit($run, $u));
            if (in_array($run->status, ['pending', 'running'], true) || $retryable->isEmpty()) {
                return;
            }
            $employees = $retryable->filter(fn ($u) => str_starts_with($u->unit_key, 'employee:'));
            if ($employees->isNotEmpty()) {
                // Employee results will change the summary plan. Never pay to retry an obsolete batch.
                $retryable = $employees;
            }
            $run->units()->whereIn('id', $retryable->pluck('id'))->where('status', 'failed')
                ->update(['status' => 'pending', 'error_code' => null, 'lease_token' => null, 'leased_until' => null]);
            // An earlier summary must be regenerated when missing employee parts are retried.
            if ($run->units()->where('status', 'pending')->whereNotIn('unit_key', ['summary', WorkReportModelRouting::MANAGEMENT])->exists()) {
                $summary = $run->units()->where('unit_key', 'summary')->firstOrFail();
                $summary->update(['status' => 'waiting', 'result' => null,
                    'input' => $employees->isNotEmpty() ? [] : $summary->input]);
            }
            $run->update(['status' => 'pending', 'result' => null, 'completed_at' => null]);
            DB::afterCommit(fn () => $this->dispatchPending($run));
        });

        return $run->refresh();
    }

    public function dispatchPending(WorkReportAnalysis $run): void
    {
        foreach ($this->activeUnits($run, $run->units()->get())->where('status', 'pending') as $unit) {
            $this->dispatchUnit((int) $unit->id);
        }
    }

    public function synchronousQueue(): bool
    {
        return config('queue.connections.'.$this->queueConnection().'.driver') === 'sync';
    }

    public function dispatchUnit(int $unitId, int $delay = 0): void
    {
        $job = GenerateWorkReportAnalysis::dispatch($unitId)->onConnection($this->queueConnection())->onQueue('ai-work-reports');
        if ($delay > 0) {
            $job->delay(now()->addSeconds($delay));
        }
    }

    private function queueConnection(): string
    {
        return config('work_report_ai.queue_connection') ?? (config('queue.default') === 'sync' ? 'sync' : 'work_report_ai');
    }

    private function ensureEnabled(): void
    {
        if (! config('work_report_ai.enabled')) {
            throw ValidationException::withMessages(['feature' => 'Phân tích báo cáo bằng AI đang tắt. Vẫn có thể đọc kết quả đã lưu.']);
        }
    }
}
