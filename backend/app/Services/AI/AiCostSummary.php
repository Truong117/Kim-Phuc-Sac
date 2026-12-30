<?php

namespace App\Services\AI;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read metadata only. Never invoke the gateway, decrypt content, or settle reservations. */
final class AiCostSummary
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const COLUMNS = ['u.id', 'u.feature', 'u.model', 'u.status', 'u.attempts', 'u.reservation_version',
        'u.input_tokens', 'u.output_tokens', 'u.estimated_cost_microusd', 'u.reserved_cost_microusd', 'u.started_at', 'u.error_code'];

    public function read(int $organizationId, CarbonImmutable $start, CarbonImmutable $end, array $filters): array
    {
        // Budget periods are environment-wide. Do not return their shared ledger to an organization.
        $base = DB::table('ai_usage_records as u')
            ->join('ai_budget_periods as p', 'p.id', '=', 'u.ai_budget_period_id')
            ->where('u.organization_id', $organizationId)
            ->where('p.environment', (string) config('app.env'))
            ->whereIn('p.provider', AiCostLedger::openAiPools())->where('u.provider', 'openai')
            ->where('u.started_at', '>=', $start->startOfDay()->utc())
            ->where('u.started_at', '<', $end->addDay()->startOfDay()->utc());
        $options = [
            'features' => (clone $base)->distinct()->orderBy('u.feature')->pluck('u.feature')->all(),
            'models' => (clone $base)->distinct()->orderBy('u.model')->pluck('u.model')->all(),
        ];
        $query = (clone $base)
            ->when($filters['feature'] ?? null, fn ($q, $value) => $q->where('u.feature', $value))
            ->when($filters['model'] ?? null, fn ($q, $value) => $q->where('u.model', $value));
        $total = $this->emptyMetrics();
        $daily = $features = $models = [];
        for ($date = $start; $date->lte($end); $date = $date->addDay()) {
            $daily[$date->toDateString()] = $this->emptyMetrics();
        }
        // Stream only the small, non-content columns; memory does not grow with request count.
        foreach ((clone $query)->select(self::COLUMNS)->lazyById(500, 'u.id', 'id') as $record) {
            $day = CarbonImmutable::parse($record->started_at, 'UTC')->setTimezone(self::TIMEZONE)->toDateString();
            $features[$record->feature] ??= $this->emptyMetrics();
            $models[$record->model] ??= $this->emptyMetrics();
            $this->add($total, $record);
            $this->add($daily[$day], $record);
            $this->add($features[$record->feature], $record);
            $this->add($models[$record->model], $record);
        }
        $lastPage = max(1, (int) ceil($total['records'] / 20));
        $page = min((int) ($filters['page'] ?? 1), $lastPage);
        $records = (clone $query)->select(self::COLUMNS)->orderByDesc('u.started_at')->orderByDesc('u.id')
            ->offset(($page - 1) * 20)->limit(20)->get()->map(function ($row): array {
                $values = (array) $row;
                foreach (['id', 'attempts', 'reservation_version', 'estimated_cost_microusd', 'reserved_cost_microusd'] as $key) {
                    $values[$key] = (int) $values[$key];
                }
                foreach (['input_tokens', 'output_tokens'] as $key) {
                    $values[$key] = $values[$key] === null ? null : (int) $values[$key];
                }
                $values['started_at'] = CarbonImmutable::parse($row->started_at, 'UTC')->toISOString();
                $values['error_code'] = $row->error_code && preg_match('/^AI_[A-Z0-9_]{1,60}$/', $row->error_code) ? $row->error_code : null;

                return $values;
            })->all();

        return [
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => self::TIMEZONE],
            'environment' => (string) config('app.env'), 'currency' => 'USD', 'fetched_at' => now('UTC')->toISOString(),
            'summary' => $total, 'daily' => $this->rows($daily), 'features' => $this->rows($features, true), 'models' => $this->rows($models, true),
            'options' => $options, 'records' => $records,
            'pagination' => ['page' => $page, 'last_page' => $lastPage, 'total' => $total['records'], 'per_page' => 20],
        ];
    }

    private function emptyMetrics(): array
    {
        return array_fill_keys(['records', 'attempts', 'input_tokens', 'output_tokens', 'estimated_cost_microusd',
            'reserved_cost_microusd', 'completed', 'failed', 'rejected', 'running', 'missing_usage', 'retried_records'], 0);
    }

    private function add(array &$metrics, object $row): void
    {
        $metrics['records']++;
        foreach (['attempts', 'input_tokens', 'output_tokens', 'estimated_cost_microusd', 'reserved_cost_microusd'] as $key) {
            $metrics[$key] += (int) ($row->{$key} ?? 0);
        }
        if (in_array($row->status, ['completed', 'failed', 'rejected', 'running'], true)) {
            $metrics[$row->status]++;
        }
        if ($row->status !== 'running' && ($row->input_tokens === null || $row->output_tokens === null)) {
            $metrics['missing_usage']++;
        }
        if ($row->attempts > 1 || $row->reservation_version > 1) {
            $metrics['retried_records']++;
        }
    }

    private function rows(array $groups, bool $sort = false): array
    {
        $rows = [];
        foreach ($groups as $key => $metrics) {
            $rows[] = ['key' => (string) $key, ...$metrics];
        }
        if ($sort) {
            usort($rows, fn ($a, $b) => $b['estimated_cost_microusd'] <=> $a['estimated_cost_microusd'] ?: strcmp($a['key'], $b['key']));
        }

        return $rows;
    }
}
