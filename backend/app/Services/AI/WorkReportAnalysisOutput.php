<?php

namespace App\Services\AI;

use RuntimeException;

final class WorkReportAnalysisOutput
{
    public const VERSION = 'work-report-v3.4';

    public const WEEKLY_SUMMARY_VERSION = 'concise-weekly-v1';

    public const SCHEMA_VERSION = 'work-report-v3.2';

    public const SECTIONS = ['overview', 'highlights', 'ongoing', 'attention', 'support', 'uncertainties', 'recommendations'];

    public static function instructions(array $settings = []): string
    {
        return ($settings['prompt_version'] ?? self::VERSION) === 'work-report-v3.3'
            ? WorkReportLegacyInstructions::text() : WorkReportFocusedInstructions::text();
    }

    public static function isFocused(array $settings): bool
    {
        return ($settings['prompt_version'] ?? null) === self::VERSION;
    }

    public static function conciseDecisions(array $settings, int $days): bool
    {
        return $days === 7 || self::isFocused($settings);
    }

    public static function canExecute(array $settings): bool
    {
        // Execute only an exact supported contract, including queued v3.3 jobs.
        // Never relabel new instructions or combine results across contracts.
        return in_array($settings['prompt_version'] ?? null, [self::VERSION, 'work-report-v3.3'], true)
            && ($settings['weekly_summary_version'] ?? null) === self::WEEKLY_SUMMARY_VERSION
            && ($settings['schema_version'] ?? null) === self::SCHEMA_VERSION
            && ($settings['work_inventory_version'] ?? null) === WorkReportWeeklyWork::VERSION
            && is_string($settings['instructions_hash'] ?? null)
            && is_string($settings['schema_hash'] ?? null)
            && hash_equals(hash('sha256', self::instructions($settings)), $settings['instructions_hash'])
            && hash_equals(WorkReportSnapshot::hash(self::schema()), $settings['schema_hash'])
            && WorkReportSummaryContract::supported($settings)
            && WorkReportManagementContract::supported($settings);
    }

    public static function assertExecutable(array $settings): void
    {
        if (! self::canExecute($settings)) {
            throw new AiGatewayException('AI_ANALYSIS_VERSION_UNAVAILABLE', 'The saved analysis contract cannot be reproduced by this worker.');
        }
    }

    public static function schema(): array
    {
        $ref = ['type' => 'object', 'properties' => [
            'report_id' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'], 'field' => ['type' => 'string', 'enum' => ['content', 'result', 'note']],
        ], 'required' => ['report_id', 'item_id', 'field'], 'additionalProperties' => false];
        $claim = ['type' => 'object', 'properties' => [
            'text' => ['type' => 'string'], 'evidence' => ['type' => 'array', 'items' => $ref],
        ], 'required' => ['text', 'evidence'], 'additionalProperties' => false];
        $properties = array_fill_keys(self::SECTIONS, ['type' => 'array', 'items' => $claim]);
        $properties['recommendations'] = ['type' => 'array', 'items' => WorkReportDecision::schema($claim)];
        $observation = ['type' => 'object', 'properties' => [
            'metric' => ['type' => 'string'], 'unit' => ['type' => 'string'], 'quantity' => ['type' => 'number'],
            'basis' => ['type' => 'string', 'enum' => ['incremental', 'cumulative', 'unclear']],
            'report_id' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'], 'field' => ['type' => 'string', 'enum' => ['content', 'result', 'note']],
        ], 'required' => ['metric', 'unit', 'quantity', 'basis', 'report_id', 'item_id', 'field'], 'additionalProperties' => false];
        $groups = WorkReportGroupedWork::schema();
        $groups['items']['properties']['evidence']['items'] = $ref;
        $properties = ['work_groups' => $groups, 'quantity_observations' => ['type' => 'array', 'items' => $observation], ...$properties];

        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public static function validate(array $result, array $reports, bool $currentContract = false, bool $conciseWeekly = false): void
    {
        if (array_diff(array_keys($result), [...self::SECTIONS, 'quantity_observations', 'work_totals', 'work_groups']) || array_diff(self::SECTIONS, array_keys($result))) {
            throw new WorkReportOutputException('unexpected_or_missing_fields', 'result');
        }
        if ($currentContract && (! array_key_exists('work_groups', $result) || ! array_key_exists('quantity_observations', $result))) {
            throw new WorkReportOutputException('missing_current_fields', 'result');
        }
        if (array_key_exists('work_groups', $result)) {
            WorkReportGroupedWork::validate($result['work_groups'], $reports, false);
        }
        if (array_key_exists('quantity_observations', $result)) {
            if (! is_array($result['quantity_observations']) || ! array_is_list($result['quantity_observations'])) {
                throw new WorkReportOutputException('expected_list', 'quantity_observations');
            }
            WorkReportWorkTotals::normalize($result['quantity_observations'], $reports);
        }
        $source = [];
        foreach ($reports as $report) {
            foreach ($report['items'] as $item) {
                $source[$report['report_id'].':'.$item['item_id']] = $item;
            }
        }
        foreach (self::SECTIONS as $field) {
            if (! is_array($result[$field]) || ! array_is_list($result[$field]) || count($result[$field]) > 12) {
                throw new WorkReportOutputException('expected_list_max_12', $field);
            }
            foreach ($result[$field] as $index => $claim) {
                $location = $field.'.'.$index;
                if (! is_array($claim) || ($field !== 'recommendations' && count($claim) !== 2)) {
                    throw new WorkReportOutputException('invalid_claim_fields', $location);
                }
                if (! is_string($claim['text'] ?? null) || trim($claim['text']) === '') {
                    throw new WorkReportOutputException('non_empty_text_required', $location.'.text');
                }
                if (strlen($claim['text']) > 2000) {
                    throw new WorkReportOutputException('text_exceeds_2000_bytes', $location.'.text');
                }
                if (! is_array($claim['evidence'] ?? null) || ! array_is_list($claim['evidence'])
                    || count($claim['evidence']) < 1 || count($claim['evidence']) > 12) {
                    throw new WorkReportOutputException('evidence_list_1_to_12_required', $location.'.evidence');
                }
                if ($field === 'recommendations') {
                    WorkReportDecision::validate($claim, $currentContract, $conciseWeekly, $field.'.'.$index);
                }
                foreach ($claim['evidence'] as $ref) {
                    if (! is_array($ref) || count($ref) !== 3 || ! is_int($ref['report_id'] ?? null)
                        || ! is_int($ref['item_id'] ?? null) || ! is_string($ref['quote'] ?? null)
                        || trim($ref['quote']) === '' || strlen($ref['quote']) > 1500) {
                        throw new RuntimeException('AI_INVALID_EVIDENCE');
                    }
                    $item = $source[$ref['report_id'].':'.$ref['item_id']] ?? null;
                    if ($item === null || ! collect(['content', 'result', 'note'])->contains(
                        fn ($key) => is_string($item[$key] ?? null) && str_contains($item[$key], $ref['quote']),
                    )) {
                        throw new RuntimeException('AI_INVALID_EVIDENCE');
                    }
                }
            }
        }
    }

    public static function fake(array $input): array
    {
        // Simulation intentionally makes only mechanically supported claims.
        $result = [...array_fill_keys(self::SECTIONS, []), 'quantity_observations' => [], 'work_groups' => []];
        if (isset($input['parts'])) {
            foreach (self::SECTIONS as $section) {
                foreach ($input['parts'] as $part) {
                    $result[$section] = array_slice(array_merge($result[$section], $part[$section]), 0, 12);
                }
            }

            return $result;
        }
        if (isset($input['daily_documents'])) {
            foreach ($input['daily_documents'] as $document) {
                array_push($result['work_groups'], ...$document['work_groups']);
            }

            return $result;
        }
        $reports = $input['reports'] ?? WorkReportWeeklyWork::reports($input['work_inventory'] ?? []);
        $result['work_groups'] = WorkReportGroupedWork::fake($reports);
        foreach ($input['reports'] ?? WorkReportWeeklyWork::reports($input['work_inventory'] ?? []) as $report) {
            foreach ($report['items'] as $item) {
                $claim = ['text' => $item['content'], 'evidence' => [[
                    'report_id' => $report['report_id'], 'item_id' => $item['item_id'], 'quote' => mb_substr($item['content'], 0, 100),
                ]]];
                $field = match ($item['status']) {
                    'BLOCKED' => 'attention', 'COMPLETED' => 'highlights', default => 'ongoing'
                };
                $claim['text'] = ($item['status'] === 'COMPLETED' ? 'Nhân viên báo đã hoàn thành (chưa xác minh nghiệm thu): ' : '').$claim['text'];
                if (count($result[$field]) < 12) {
                    $result[$field][] = $claim;
                }
                if ($item['status'] === 'BLOCKED' && count($result['recommendations']) < 12) {
                    $claim['text'] = 'Hỏi người báo cáo về nguyên nhân và hỗ trợ cần thiết cho đầu việc này.';
                    $result['recommendations'][] = WorkReportDecision::fake($claim, ($input['period']['days'] ?? null) === 7 || ($input['report_style'] ?? null) === 'focused-v1');
                }
            }
        }

        return $result;
    }
}
