<?php

namespace Tests\Unit;

use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportDecision;
use App\Services\AI\WorkReportEvidence;
use App\Services\AI\WorkReportEvidenceException;
use App\Services\AI\WorkReportManagementContract;
use App\Services\AI\WorkReportSummaryContract;
use PHPUnit\Framework\TestCase;

class WorkReportManagementContractTest extends TestCase
{
    public function test_only_complete_management_contracts_and_legacy_runs_are_supported(): void
    {
        $legacy = WorkReportSummaryContract::settings();
        $profile = ['management' => ['model' => 'gpt-6.2-sol']];
        $contract = WorkReportManagementContract::settings();
        $this->assertTrue(WorkReportManagementContract::supported($legacy));
        $this->assertTrue(WorkReportManagementContract::supported([...$legacy, ...$profile, ...$contract]));
        $this->assertFalse(WorkReportManagementContract::supported($profile));
        $this->assertFalse(WorkReportManagementContract::supported($contract));
        foreach (array_keys($contract) as $key) {
            $candidate = [...$profile, ...$contract];
            unset($candidate[$key]);
            $this->assertFalse(WorkReportManagementContract::supported($candidate));
            $candidate[$key] = 'changed';
            $this->assertFalse(WorkReportManagementContract::supported($candidate));
        }
    }

    public function test_management_can_only_write_recommendations_with_the_existing_evidence_rules(): void
    {
        $schema = WorkReportManagementContract::schema();
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['recommendations'], $schema['required']);
        $this->assertSame(['recommendations' => WorkReportSummaryContract::schema()['properties']['recommendations']], $schema['properties']);
    }

    public function test_management_only_sees_the_verified_summary_and_can_only_cite_its_sources(): void
    {
        $reports = [['report_id' => 1, 'items' => [['item_id' => 5, 'content' => 'Đang chờ duyệt mẫu mới.', 'note' => 'Thông tin riêng']]]];
        $claim = ['text' => 'Chờ duyệt mẫu', 'evidence' => [['report_id' => 1, 'item_id' => 5, 'quote' => 'chờ duyệt mẫu']]];
        $input = WorkReportManagementContract::input(
            ['attention' => [$claim], 'recommendations' => [$claim], 'work_inventory' => $reports],
            ['period' => ['days' => 1], 'source_scope' => 'complete', 'missing_units' => 1, 'review_feedback' => 'Ưu tiên việc chờ duyệt',
                'parts' => [['work_inventory' => $reports]], '_batch_ids' => [123]],
        );
        $this->assertSame([
            'analysis_stage' => 'management', 'period' => ['days' => 1], 'source_scope' => 'partial', 'missing_units' => 1,
            'review_feedback' => 'Ưu tiên việc chờ duyệt', 'parts' => [['attention' => [$claim]]],
        ], $input);
        $input = WorkReportEvidence::prepare($input, $reports);
        $output = [...array_fill_keys(WorkReportAnalysisOutput::SECTIONS, []), 'work_groups' => [], 'quantity_observations' => []];
        $output['recommendations'] = [WorkReportDecision::fake(['text' => 'Xác nhận mẫu',
            'evidence' => [['report_id' => 1, 'item_id' => 5, 'field' => 'content']]], true)];
        $bound = WorkReportEvidence::bind($output, $reports, $input);
        $this->assertSame($claim['evidence'], $bound['recommendations'][0]['evidence']);

        $output['recommendations'][0]['evidence'][0]['field'] = 'note';
        $this->expectException(WorkReportEvidenceException::class);
        WorkReportEvidence::bind($output, $reports, $input);
    }
}
