<?php

namespace Tests\Unit;

use App\Services\AI\AiGatewayException;
use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportDailyDocuments;
use App\Services\AI\WorkReportSalesContext;
use App\Services\AI\WorkReportSummaryBatches;
use PHPUnit\Framework\TestCase;

class WorkReportFocusedContextTest extends TestCase
{
    private function snapshot(): array
    {
        return ['period' => ['start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'days' => 30],
            'reports' => array_map(fn ($id) => ['report_id' => $id, 'employee_id' => 7, 'date' => '2026-11-0'.$id,
                'items' => [['item_id' => $id, 'content' => 'Bán hàng', 'result' => 'Đã bán 10 sp; Doanh thu 1 triệu', 'note' => null, 'status' => 'COMPLETED']]], [1, 2]),
            'daily_coverage' => ['missing_report_ids' => []],
            'daily_documents' => array_map(fn ($id) => ['report_id' => $id, 'employee_id' => 7, 'document_id' => $id,
                'source_hash' => str_repeat('a', 64), 'observations' => [],
                'work_groups' => [['title' => 'Bán hàng', 'text' => str_repeat('a', 650),
                    'evidence' => [['report_id' => $id, 'item_id' => $id, 'quote' => 'Bán hàng']]]]], [1, 2])];
    }

    public function test_daily_fragments_keep_one_whole_person_period_sales_scope_with_bounded_inputs(): void
    {
        $snapshot = $this->snapshot();
        $settings = ['prompt_version' => WorkReportAnalysisOutput::VERSION, 'unit_input_bytes' => 2300, 'max_units' => 200];
        $inputs = WorkReportDailyDocuments::inputs($snapshot, $settings, null);
        $this->assertCount(2, $inputs);
        $reports = [];
        foreach ($inputs as $input) {
            $this->assertSame('2000000', $input['sales_metrics']['revenue']['value']);
            $this->assertSame('20', $input['sales_metrics']['quantity']['value']);
            $this->assertSame('employee_period', $input['sales_scope']['kind']);
            $this->assertSame(7, $input['sales_scope']['employee_id']);
            $this->assertLessThanOrEqual(2300, strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
            array_push($reports, ...array_column($input['reports'], 'report_id'));
        }
        $this->assertSame([1, 2], $reports);
        $this->assertSame([], WorkReportSalesContext::fields($snapshot, ['prompt_version' => 'work-report-v3.3']));
    }

    public function test_summary_batches_budget_for_the_same_company_period_facts_without_changing_claims(): void
    {
        $context = WorkReportSalesContext::fields($this->snapshot(), ['prompt_version' => WorkReportAnalysisOutput::VERSION]);
        $result = array_fill_keys(WorkReportAnalysisOutput::SECTIONS, []);
        $result['overview'] = array_map(fn ($id) => ['text' => str_repeat('a', 200),
            'evidence' => [['report_id' => $id, 'item_id' => $id, 'quote' => 'Bán hàng']]], range(1, 6));
        $planner = new WorkReportSummaryBatches;
        $plans = $planner->plan([['id' => 1, 'result' => $result]], ['days' => 30], null, 1, 1800, 2, $context);
        $this->assertGreaterThan(1, count($plans));
        $claims = [];
        foreach ($plans as $plan) {
            $input = $plan['input'];
            $this->assertLessThanOrEqual(1800, strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
            $this->assertSame($context['sales_metrics'], $input['sales_metrics']);
            $this->assertSame('company_period', $input['sales_scope']['kind']);
            $this->assertSame('partial', $input['source_scope']);
            array_push($claims, ...$input['parts']);
        }
        $this->assertSame($result, $planner->merge($claims));
        // A fact block that cannot fit must fail before a provider call, never truncate a claim.
        $this->expectException(AiGatewayException::class);
        $planner->plan([['id' => 1, 'result' => $result]], ['days' => 30], null, 0, 700, 2, $context);
    }
}
