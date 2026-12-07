<?php

namespace Tests\Unit;

use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportDecision;
use App\Services\AI\WorkReportOutputException;
use App\Services\AI\WorkReportSnapshot;
use App\Services\AI\WorkReportSummaryContract;
use App\Services\AI\WorkReportWeeklyWork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkReportSummaryContractTest extends TestCase
{
    public function test_frozen_legacy_contract_remains_executable_and_partial_or_changed_summary_contract_is_rejected(): void
    {
        $legacy = ['prompt_version' => WorkReportAnalysisOutput::VERSION,
            'weekly_summary_version' => WorkReportAnalysisOutput::WEEKLY_SUMMARY_VERSION,
            'schema_version' => WorkReportAnalysisOutput::SCHEMA_VERSION,
            'work_inventory_version' => WorkReportWeeklyWork::VERSION,
            'instructions_hash' => hash('sha256', WorkReportAnalysisOutput::instructions()),
            'schema_hash' => WorkReportSnapshot::hash(WorkReportAnalysisOutput::schema())];
        $this->assertTrue(WorkReportAnalysisOutput::canExecute($legacy));
        $this->assertTrue(WorkReportAnalysisOutput::canExecute([...$legacy, ...WorkReportSummaryContract::settings()]));
        foreach (array_keys(WorkReportSummaryContract::settings()) as $key) {
            $changed = [...$legacy, ...WorkReportSummaryContract::settings()];
            unset($changed[$key]);
            $this->assertFalse(WorkReportAnalysisOutput::canExecute($changed));
            $changed[$key] = 'unknown-contract';
            $this->assertFalse(WorkReportAnalysisOutput::canExecute($changed));
        }
    }

    public static function invalidOutputs(): array
    {
        return [
            'too many claims' => ['claims', 'expected_list_max_12', 'overview'],
            'too many references' => ['references', 'evidence_list_1_to_12_required', 'overview.0.evidence'],
            'long Vietnamese text' => ['long_text', 'text_exceeds_2000_bytes', 'overview.0.text'],
            'missing action' => ['action', 'non_empty_text_required', 'recommendations.0.action'],
            'missing outcome' => ['expected_outcome', 'non_empty_text_required', 'recommendations.0.expected_outcome'],
            'invalid priority' => ['priority', 'invalid_decision_fields_or_priority', 'recommendations.0'],
        ];
    }

    #[DataProvider('invalidOutputs')]
    public function test_rejections_identify_the_rule_and_path_without_including_report_content(string $case, string $reason, string $location): void
    {
        $reports = [['report_id' => 1, 'items' => [['item_id' => 1, 'content' => 'Private report source']]]];
        $claim = ['text' => 'Private report source', 'evidence' => [['report_id' => 1, 'item_id' => 1, 'quote' => 'Private report source']]];
        $result = [...array_fill_keys(WorkReportAnalysisOutput::SECTIONS, []), 'work_groups' => [], 'quantity_observations' => []];
        $result['overview'] = [$claim];
        if ($case === 'claims') {
            $result['overview'] = array_fill(0, 13, $claim);
        } elseif ($case === 'references') {
            $result['overview'][0]['evidence'] = array_fill(0, 13, $claim['evidence'][0]);
        } elseif ($case === 'long_text') {
            $result['overview'][0]['text'] = str_repeat('ế', 1000);
        } else {
            $result['recommendations'] = [WorkReportDecision::fake($claim, true)];
            $result['recommendations'][0][$case] = $case === 'priority' ? 'urgent' : '';
        }
        try {
            WorkReportAnalysisOutput::validate($result, $reports, true, true);
            $this->fail('Invalid output should not be silently truncated or accepted.');
        } catch (WorkReportOutputException $exception) {
            $this->assertSame('AI_INVALID_SCHEMA', $exception->getMessage());
            $this->assertSame($reason, $exception->reason);
            $this->assertSame($location, $exception->location);
            $this->assertStringNotContainsString('Private report source', $exception->getMessage().$exception->reason.$exception->location);
        }
    }
}
