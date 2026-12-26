<?php

namespace App\Services\AI\Daily;

use App\Jobs\GenerateDailyReportDocument;
use App\Models\DailyReport;
use App\Models\DailyReportAiDocument;
use App\Models\DailyReportAiUnit;
use App\Models\User;
use App\Services\AI\OpenAiGateway;
use App\Services\AI\WorkReportBudgetPolicy;
use App\Services\AI\WorkReportSnapshot;
use App\Services\AuthorizationService;
use App\Services\ReportClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyDocumentService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly ReportClock $clock,
    ) {}

    private function eligible(User $viewer): Builder
    {
        abort_unless($this->authorization->allows($viewer, 'ai.insights.view') && $this->authorization->allows($viewer, 'reports.view'), 403);

        return app(WorkReportSnapshot::class)->scopedReports($viewer)->where('locked_at', '<=', $this->clock->now()->utc());
    }

    private function enabled(): void
    {
        abort_unless(config('daily_report_ai.enabled'), 409, 'Daily document feature is disabled.');
    }

    public function listing(User $viewer, string $date, int $page): array
    {
        $query = $this->eligible($viewer)->whereDate('report_date', $date);
        if (! config('daily_report_ai.enabled')) {
            return ['enabled' => false, 'date' => $date, 'reports' => [], 'total' => 0, 'page' => $page, 'last_page' => 1];
        }
        $allReportIds = (clone $query)->select('daily_reports.id');
        $reports = $query->with(['items', 'user:id,name'])->orderBy('id')->paginate(25, ['*'], 'page', $page);
        $documents = DailyReportAiDocument::query()->with('units')->whereIn('daily_report_id', $reports->pluck('id'))
            ->orderByDesc('id')->get()->unique('daily_report_id')->keyBy('daily_report_id');

        $latest = DailyReportAiDocument::query()->whereIn('daily_report_id', $allReportIds)
            ->selectRaw('MAX(id)')->groupBy('daily_report_id');
        $statuses = DailyReportAiDocument::query()->whereIn('id', $latest)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $scope = app(WorkReportSnapshot::class)->scope($viewer);
        $company = collect($scope['restrictions'])->every(fn ($restriction) => $restriction[0] === 'organization');
        $summary = ['total' => $reports->total(), 'completed' => (int) ($statuses['completed'] ?? 0),
            'processing' => (int) ($statuses['pending'] ?? 0) + (int) ($statuses['running'] ?? 0),
            'failed' => (int) ($statuses['partial'] ?? 0) + (int) ($statuses['failed'] ?? 0),
            'not_started' => $reports->total() - $statuses->sum()];

        $headroom = $documents->contains(fn ($doc) => $doc->units->contains('error_code', DailyDocumentBudget::BLOCKED))
            ? DailyDocumentBudget::headroom() : 0;

        return ['enabled' => true, 'company_scope' => $company, 'summary' => $summary, 'date' => $date, 'total' => $reports->total(), 'page' => $reports->currentPage(), 'last_page' => $reports->lastPage(),
            'reports' => $reports->map(function ($report) use ($documents, $headroom) {
                $snapshot = DailyReportSource::capture($report);
                $document = $documents->get($report->id);
                $hash = DailyReportSource::hash($snapshot);
                $payload = $document ? $this->payload($document) : null;
                if ($document) {
                    $cost = DailyDocumentBudget::recoveryCost($document, $hash);
                    $payload['can_recover_budget'] = ! $payload['requires_new_document'] && $cost > 0
                        && $cost <= $headroom && ! $this->superseded($document);
                }

                return ['report_id' => $report->id, 'employee_name' => $report->user?->name ?? '',
                    'source' => $snapshot, 'document' => $payload,
                    'source_changed' => $document && $document->source_hash !== $hash];
            })->all()];
    }

    private function settings(): array
    {
        $settings = ['driver' => config('daily_report_ai.driver'), 'model' => config('daily_report_ai.model'),
            'schema' => DailyReportOutput::VERSION, 'source' => DailyReportSource::VERSION, 'prompt' => 'daily-document-v4',
            'unit_bytes' => (int) config('daily_report_ai.unit_bytes'), 'max_parts' => (int) config('daily_report_ai.max_parts'),
            'max_attempts' => min(2, max(1, (int) config('daily_report_ai.max_attempts'))),
            'instructions_hash' => hash('sha256', DailyDocumentContract::instructions()),
            'schema_hash' => DailyReportSource::hash(DailyDocumentContract::schema()),
            'max_document_budget_usd' => (float) config('daily_report_ai.max_document_budget_usd')];
        $gateway = config('daily_report_ai.gateway');
        unset($gateway['api_key']);
        $gateway['monthly_budget_usd'] = DailyDocumentBudget::monthlyCap();
        $settings['gateway'] = $gateway;
        if (! in_array($settings['driver'], ['fake', 'openai'], true)) {
            throw ValidationException::withMessages(['driver' => 'Driver AI ngày không được hỗ trợ.']);
        }
        if ($settings['driver'] === 'openai' && ! (new OpenAiGateway([...$gateway, 'api_key' => config('daily_report_ai.gateway.api_key')]))->isConfigured()) {
            throw ValidationException::withMessages(['driver' => 'Luna chưa đủ cấu hình khóa API, giá token và hạn mức.']);
        }

        return $settings;
    }

    private function allocate(User $viewer, DailyReport $report, array $settings): DailyReportAiDocument
    {
        $reportId = (int) $report->id;
        $snapshot = DailyReportSource::capture($report);
        $parts = DailyReportSource::parts($snapshot, $settings['unit_bytes'], $settings['max_parts']);
        if ($settings['driver'] === 'openai') {
            $maximum = count($parts) * $settings['max_attempts'] * ($settings['gateway']['max_input_tokens'] * $settings['gateway']['input_usd_per_million_tokens']
                + $settings['gateway']['max_output_tokens'] * $settings['gateway']['output_usd_per_million_tokens']);
            if ($settings['max_document_budget_usd'] <= 0 || $maximum > (int) round($settings['max_document_budget_usd'] * 1000000)) {
                throw ValidationException::withMessages(['budget' => 'Báo cáo vượt dự phòng ngân sách ngày, gồm cả các lần thử lại. Chưa tạo lượt AI.']);
            }
        }
        $sourceHash = DailyReportSource::hash($snapshot);
        // Existing rows included the monthly cap in their key. Reuse those rows as
        // well, so a cap change never causes the dispatcher to replay paid work.
        $content = WorkReportBudgetPolicy::contentSettings($settings);
        $fingerprint = DailyReportSource::hash($content);
        $existing = DailyReportAiDocument::query()->where('daily_report_id', $reportId)
            ->where('source_hash', $sourceHash)->latest('id')->get(['id', 'analysis_config'])
            ->first(fn ($doc) => DailyReportSource::hash(WorkReportBudgetPolicy::contentSettings($doc->analysis_config)) === $fingerprint);
        if ($existing) {
            return $existing;
        }
        $key = DailyReportSource::hash([$report->organization_id, $reportId, $sourceHash, $content]);
        $document = DailyReportAiDocument::query()->createOrFirst(['cache_key' => $key], [
            'organization_id' => $report->organization_id, 'daily_report_id' => $reportId,
            'requested_by_user_id' => $viewer->id, 'report_date' => $report->report_date,
            'source_hash' => $sourceHash, 'snapshot' => $snapshot, 'analysis_config' => $settings,
            'status' => 'pending', 'captured_at' => now(),
        ]);
        if ($document->wasRecentlyCreated) {
            foreach ($parts as $part => $input) {
                $unit = $document->units()->create(['part' => $part, 'input' => $input, 'status' => 'pending']);
                DB::afterCommit(fn () => GenerateDailyReportDocument::dispatch($unit->id)->onConnection(config('daily_report_ai.queue_connection'))->onQueue('ai-daily-reports'));
            }
        }

        return $document;
    }

    public function request(User $viewer, int $reportId): array
    {
        $this->enabled();
        $query = $this->eligible($viewer);
        $settings = $this->settings();
        $document = DB::transaction(function () use ($viewer, $reportId, $settings, $query) {
            return $this->allocate($viewer, $query->with('items')->lockForUpdate()->findOrFail($reportId), $settings);
        });

        return $this->payload($document->fresh());
    }

    public function requestDate(User $viewer, string $date): array
    {
        $this->enabled();
        $query = $this->eligible($viewer)->whereDate('report_date', $date);
        $connection = config('daily_report_ai.queue_connection');
        if (! is_array(config("queue.connections.$connection")) || config("queue.connections.$connection.driver") === 'sync') {
            throw ValidationException::withMessages(['queue' => 'Tổng hợp toàn công ty cần hàng đợi nền được cấu hình.']);
        }
        $settings = $this->settings();

        return DB::transaction(function () use ($viewer, $date, $query, $settings): array {
            $limit = max(1, (int) config('daily_report_ai.max_batch_reports', 500));
            $reports = $query->with('items')->orderBy('daily_reports.id')->limit($limit + 1)->lockForUpdate()->get();
            if ($reports->count() > $limit) {
                throw ValidationException::withMessages(['date' => 'Vượt số báo cáo hỗ trợ trong một lượt. Không báo cáo nào được tạo hoặc bị cắt bỏ.']);
            }
            $counts = ['date' => $date, 'total' => $reports->count(), 'created' => 0, 'reused' => 0, 'failed' => 0];
            foreach ($reports as $report) {
                // Batch creation never retries or replaces an existing compatible source.
                // A failed older provider contract is rebuilt only by an explicit per-report action.
                $hash = DailyReportSource::hash(DailyReportSource::capture($report));
                $document = DailyReportAiDocument::query()->where('daily_report_id', $report->id)
                    ->where('source_hash', $hash)->orderByDesc('id')->get()->first(fn ($candidate) => ($candidate->analysis_config['schema'] ?? null) === $settings['schema']
                        && ($candidate->analysis_config['driver'] ?? null) === $settings['driver']);
                $document ??= $this->allocate($viewer, $report, $settings);
                $counts[$document->wasRecentlyCreated ? 'created' : 'reused']++;
                if (in_array($document->status, ['partial', 'failed'], true)) {
                    $counts['failed']++;
                }
            }

            return $counts;
        });
    }

    public function authorized(User $viewer, int $documentId): DailyReportAiDocument
    {
        $this->enabled();
        // Query the current source permission before exposing any historical document payload.
        $allowed = $this->eligible($viewer)->select('daily_reports.id');

        return DailyReportAiDocument::query()->whereIn('daily_report_id', $allowed)->findOrFail($documentId);
    }

    public function show(User $viewer, int $id): array
    {
        return $this->payload($this->authorized($viewer, $id));
    }

    public function recoverBudget(User $viewer, string $date, array $ids): array
    {
        $this->enabled();
        $query = $this->eligible($viewer)->whereDate('report_date', $date)
            ->whereIn('daily_reports.id', DailyReportAiDocument::query()->select('daily_report_id')->whereIn('id', $ids));
        $connection = config('daily_report_ai.queue_connection');
        if (! is_array(config("queue.connections.$connection")) || config("queue.connections.$connection.driver") === 'sync'
            || count($ids) > min(25, (int) config('daily_report_ai.max_batch_reports'))) {
            throw ValidationException::withMessages(['queue' => 'Kiểm tra cấu hình hàng đợi và giới hạn số báo cáo trước khi khôi phục.']);
        }
        $this->settings();

        return DB::transaction(function () use ($query, $viewer, $ids) {
            $reports = $query->with('items')->orderBy('daily_reports.id')->lockForUpdate()->get();
            $headroom = DailyDocumentBudget::headroom();
            $queued = 0;
            foreach ($reports as $report) {
                $document = DailyReportAiDocument::query()->where('daily_report_id', $report->id)
                    ->latest('id')->lockForUpdate()->first();
                if (! $document || ! in_array($document->id, $ids, true) || ! $this->current($document)) {
                    continue;
                }
                $document->setRelation('units', $document->units()->lockForUpdate()->get());
                $cost = DailyDocumentBudget::recoveryCost($document, DailyReportSource::hash(DailyReportSource::capture($report)));
                if ($cost > 0 && $cost <= $headroom && ! $this->superseded($document)
                    && $this->queueFailed($viewer, $document, DailyDocumentBudget::monthlyCap())) {
                    $headroom -= $cost;
                    $queued++;
                }
            }

            return ['queued' => $queued, 'skipped' => count($ids) - $queued];
        });
    }

    public function retry(User $viewer, int $id): array
    {
        DB::transaction(function () use ($viewer, $id): void {
            $document = $this->authorized($viewer, $id);
            $document = DailyReportAiDocument::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($this->current($document), 409);
            $this->queueFailed($viewer, $document);
        });

        return $this->show($viewer, $id);
    }

    // The ordinary retry cannot opt into a higher cap. Only the dedicated,
    // explicitly confirmed action can reclaim a pre-reservation rejection.
    private function queueFailed(User $viewer, DailyReportAiDocument $document, ?float $recoveryCap = null): bool
    {
        $limit = (int) $document->analysis_config['max_attempts'];
        $queued = false;
        foreach ($document->units->where('status', 'failed') as $unit) {
            if ($recoveryCap !== null) {
                if (! DailyDocumentBudget::blocked($unit, $limit)) {
                    continue;
                }
                // Reuse only the last slot denied before the HTTP call. Earlier paid attempts stay counted.
                $unit->attempts = $unit->attempts - 1;
            } elseif (in_array($unit->error_code, [DailyDocumentBudget::BLOCKED, 'AI_DAILY_SOURCE_CHANGED'], true) || $unit->attempts >= $limit) {
                continue;
            }
            $unit->update(['status' => 'pending', 'error_code' => null]);
            GenerateDailyReportDocument::dispatch($unit->id, $recoveryCap)
                ->onConnection(config('daily_report_ai.queue_connection'))->onQueue('ai-daily-reports')->afterCommit();
            $queued = true;
        }
        if ($queued) {
            $document->update(['requested_by_user_id' => $viewer->id]);
            self::settle($document);
        }

        return $queued;
    }

    public function recoverySourceCurrent(User $viewer, DailyReportAiDocument $document): bool
    {
        $report = $this->eligible($viewer)->with('items')->findOrFail($document->daily_report_id);

        return $document->source_hash === DailyReportSource::hash(DailyReportSource::capture($report))
            && ! $this->superseded($document);
    }

    private function superseded(DailyReportAiDocument $document): bool
    {
        return DailyReportAiDocument::query()->where('daily_report_id', $document->daily_report_id)
            ->where('id', '!=', $document->id)
            ->where(function ($query) use ($document) {
                $query->where('id', '>', $document->id)->orWhere(fn ($q) => $q->where('source_hash', $document->source_hash)
                    ->whereIn('status', ['completed', 'running', 'pending']));
            })->get(['id', 'analysis_config'])->contains(fn ($other) => $other->id > $document->id
                || (($other->analysis_config['driver'] ?? null) === 'openai'
                    && ($other->analysis_config['schema'] ?? null) === DailyReportOutput::VERSION));
    }

    private function current(DailyReportAiDocument $document): bool
    {
        return ($document->analysis_config['schema'] ?? null) === DailyReportOutput::VERSION
            && ($document->analysis_config['driver'] ?? null) === config('daily_report_ai.driver')
            && ($document->analysis_config['instructions_hash'] ?? null) === hash('sha256', DailyDocumentContract::instructions())
            && ($document->analysis_config['schema_hash'] ?? null) === DailyReportSource::hash(DailyDocumentContract::schema());
    }

    private function payload(DailyReportAiDocument $document): array
    {
        // All callers obtained sources through eligible(), including the request cache-hit path.
        $document->loadMissing('units');
        $units = $document->units;
        $current = $this->current($document);

        return ['id' => $document->id, 'report_id' => $document->daily_report_id,
            'status' => $document->status, 'requires_new_document' => ! $current, 'source' => $document->snapshot, 'source_hash' => $document->source_hash,
            'mode' => $document->analysis_config['driver'], 'model' => $document->analysis_config['driver'] === 'fake' ? null : $document->analysis_config['model'],
            'captured_at' => $document->captured_at->toIso8601String(), 'result' => $document->result,
            'completed_units' => $units->where('status', 'completed')->count(), 'total_units' => $units->count(),
            'units' => $units->map(fn ($u) => ['id' => $u->id, 'part' => $u->part, 'status' => $u->status,
                'attempts' => $u->attempts, 'error_code' => $u->error_code,
                'can_retry' => $current && $u->status === 'failed' && ! in_array($u->error_code, [DailyDocumentBudget::BLOCKED, 'AI_DAILY_SOURCE_CHANGED'], true)
                    && $u->attempts < $document->analysis_config['max_attempts']])->all()];
    }

    public static function settle(DailyReportAiDocument $document): void
    {
        DB::transaction(function () use ($document): void {
            $document = DailyReportAiDocument::query()->lockForUpdate()->findOrFail($document->id);
            $units = $document->units()->get();
            $completed = $units->where('status', 'completed');
            $active = $units->whereIn('status', ['pending', 'running'])->isNotEmpty();
            $status = $active ? 'running' : ($completed->count() === $units->count() ? 'completed' : ($completed->isNotEmpty() ? 'partial' : 'failed'));
            $document->update(['status' => $status,
                'result' => $completed->isEmpty() ? null : DailyReportOutput::assemble($completed->pluck('result')->all(), $document->snapshot),
                'completed_at' => $active ? null : now()]);
        });
    }

    public function recover(): int
    {
        $recovered = 0;
        $stalePending = now()->subSeconds(480);
        $candidates = DailyReportAiUnit::query()->where(function ($query) use ($stalePending): void {
            $query->where(fn ($q) => $q->where('status', 'running')->where('leased_until', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', 'pending')->where('updated_at', '<=', $stalePending));
        })->get();
        foreach ($candidates as $unit) {
            $query = DailyReportAiUnit::query()->whereKey($unit->id)->where('status', $unit->status);
            if ($unit->status === 'running') {
                $query->where('lease_token', $unit->lease_token)->where('leased_until', '<=', now());
            } else {
                $query->where('updated_at', '<=', $stalePending);
            }
            $changed = $query->update(['status' => 'failed',
                'error_code' => $unit->status === 'running' ? 'AI_WORKER_INTERRUPTED' : 'AI_DISPATCH_INTERRUPTED',
                'lease_token' => null, 'leased_until' => null]);
            if ($changed) {
                $recovered++;
                self::settle(DailyReportAiDocument::query()->findOrFail($unit->daily_report_ai_document_id));
            }
        }

        return $recovered;
    }
}
