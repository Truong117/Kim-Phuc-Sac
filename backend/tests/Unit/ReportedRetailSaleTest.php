<?php

namespace Tests\Unit;

use App\Services\AI\ReportedSalesTotals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReportedRetailSaleTest extends TestCase
{
    private function calculate(string $result): array
    {
        return ReportedSalesTotals::calculate([['report_id' => 1, 'employee_id' => 1, 'date' => '2026-12-02',
            'items' => [['item_id' => 1, 'content' => 'Bán hàng', 'result' => $result, 'note' => '']]]],
            ['start_date' => '2026-11-29', 'end_date' => '2026-12-05'])['total'];
    }

    public function test_nested_gift_parentheses_preserve_all_explicit_paid_products(): void
    {
        $totals = $this->calculate('Doanh số 10.800.000 vnđ (3 B5, 3 căng bóng, 3 dưỡng sáng (tặng mỗi thứ 1 loại và 5 miếng mặt nạ))');
        $this->assertSame('10800000', $totals['revenue']['value']);
        $this->assertSame('9', $totals['quantity']['value']);
        $this->assertSame('confirmed', $totals['quantity']['status']);
    }

    public function test_a_gift_note_between_paid_products_does_not_drop_later_paid_products(): void
    {
        $totals = $this->calculate('Doanh số 4.200.000 vnđ (2 B5 (tặng 1 mặt nạ), 1 dưỡng sáng da)');
        $this->assertSame('4200000', $totals['revenue']['value']);
        $this->assertSame('3', $totals['quantity']['value']);
    }

    private function reportItems(array $items, string $start = '2026-11-29', string $end = '2026-12-05'): array
    {
        return ReportedSalesTotals::calculate([['report_id' => 1, 'employee_id' => 1, 'date' => '2026-12-02', 'items' => $items]],
            ['start_date' => $start, 'end_date' => $end])['total'];
    }

    private function sales(): array
    {
        return [
            ['item_id' => 1, 'content' => 'Bán hàng', 'result' => 'Doanh số 4.200.000 vnđ (2 điều trị, 1 dưỡng sáng da, tặng 1 dưỡng sáng da)', 'note' => ''],
            ['item_id' => 2, 'content' => 'Bán hàng', 'result' => 'Doanh số 10.800.000 vnđ (3 B5, 3 căng bóng, 3 dưỡng sáng (tặng mỗi thứ 1 loại và 5 miếng mặt nạ))', 'note' => ''],
        ];
    }

    public function test_distinct_retail_items_in_one_report_add_in_day_week_and_month_without_gifts(): void
    {
        foreach ([['2026-12-02', '2026-12-02'], ['2026-11-29', '2026-12-05'], ['2026-12-01', '2026-12-31']] as [$start, $end]) {
            $totals = $this->reportItems($this->sales(), $start, $end);
            $this->assertSame('15000000', $totals['revenue']['value']);
            $this->assertSame('12', $totals['quantity']['value']);
            $this->assertSame('confirmed', $totals['revenue']['status']);
            $this->assertSame('confirmed', $totals['quantity']['status']);
            $this->assertSame(1, $totals['revenue']['source_report_count']);
        }
    }

    public function test_explicit_daily_total_supersedes_retail_details_for_both_metrics(): void
    {
        $items = [...$this->sales(), ['item_id' => 3, 'content' => 'Bán hàng',
            'result' => 'Tổng doanh số 15.000.000 vnđ (2 điều trị, 4 dưỡng sáng da, 3 B5, 3 căng bóng)', 'note' => '']];
        $totals = $this->reportItems($items);
        $this->assertSame('15000000', $totals['revenue']['value']);
        $this->assertSame('12', $totals['quantity']['value']);
        $items[2]['result'] = 'Tổng doanh số 14.000.000 vnđ (2 điều trị, 4 dưỡng sáng da, 3 B5, 3 căng bóng)';
        $this->assertNull($this->reportItems($items)['revenue']['value']);
    }

    public function test_a_today_work_caption_does_not_turn_distinct_sales_into_daily_totals(): void
    {
        $items = $this->sales();
        foreach ($items as &$item) {
            $item['content'] = 'Bán hàng hôm nay';
        }
        unset($item);
        $totals = $this->reportItems($items);
        $this->assertSame('15000000', $totals['revenue']['value']);
        $this->assertSame('12', $totals['quantity']['value']);
    }

    public function test_revenue_qualified_as_today_or_in_the_day_is_still_a_day_total(): void
    {
        foreach (['Doanh số hôm nay', 'Doanh số trong ngày'] as $label) {
            $items = [...$this->sales(), ['item_id' => 3, 'content' => 'Bán hàng', 'result' => $label.' 15.000.000 vnđ (2 điều trị, 4 dưỡng sáng da, 3 B5, 3 căng bóng)', 'note' => '']];
            $totals = $this->reportItems($items);
            $this->assertSame('15000000', $totals['revenue']['value']);
            $this->assertSame('12', $totals['quantity']['value']);
        }
    }

    public function test_known_revenue_still_adds_when_a_retail_item_lacks_product_quantity(): void
    {
        $items = $this->sales();
        $items[1]['result'] = 'Doanh số 10.800.000 vnđ (B5, 3 căng bóng, 3 dưỡng sáng (tặng 1 mặt nạ))';
        $totals = $this->reportItems($items);
        $this->assertSame('15000000', $totals['revenue']['value']);
        $this->assertSame('needs_confirmation', $totals['quantity']['status']);
        $this->assertNull($totals['quantity']['value']);
    }

    public function test_repeated_order_is_not_added_but_different_order_ids_can_have_identical_products(): void
    {
        $items = $this->sales();
        $items[0]['content'] = $items[1]['content'] = 'Bán hàng đơn DH001';
        $this->assertNull($this->reportItems($items)['revenue']['value']);
        $items[1]['result'] = $items[0]['result'];
        $items[1]['content'] = 'Bán hàng đơn DH002';
        $totals = $this->reportItems($items);
        $this->assertSame('8400000', $totals['revenue']['value']);
        $this->assertSame('6', $totals['quantity']['value']);
    }

    public function test_identical_unidentified_retail_lines_remain_for_review_instead_of_being_doubled(): void
    {
        $items = $this->sales();
        $items[1]['result'] = $items[0]['result'];
        $totals = $this->reportItems($items);
        $this->assertNull($totals['revenue']['value']);
        $this->assertNull($totals['quantity']['value']);
        $this->assertSame('conflicting_totals', $totals['revenue']['issues'][0]['reason']);
    }

    public function test_cumulative_or_previous_day_note_is_not_a_new_sale(): void
    {
        $totals = $this->calculate('Doanh số 4.200.000 vnđ (2 B5, 1 dưỡng sáng da; đã báo cáo hôm qua)');
        $this->assertNull($totals['revenue']['value']);
        $this->assertSame('cumulative', $totals['revenue']['issues'][0]['reason']);
    }

    public function test_repeated_retail_amount_in_other_fields_is_one_fact_not_extra_sales(): void
    {
        $items = $this->sales();
        $items[0]['content'] = 'Doanh thu từ đơn DH001: 4.200.000 đồng';
        $items[0]['note'] = 'Doanh thu đơn DH001: 4.200.000 đồng';
        $items[1]['note'] = $items[1]['result'];
        $totals = $this->reportItems($items);
        $this->assertSame('15000000', $totals['revenue']['value']);
        $this->assertSame('12', $totals['quantity']['value']);
    }

    public function test_a_conflicting_unscoped_amount_in_a_note_is_not_assumed_to_be_a_daily_total(): void
    {
        $items = [$this->sales()[0]];
        $items[0]['note'] = 'Doanh số 5.000.000 đồng';
        $totals = $this->reportItems($items);
        $this->assertNull($totals['revenue']['value']);
        $this->assertSame('conflicting_totals', $totals['revenue']['issues'][0]['reason']);
    }

    public static function incompleteQuantities(): array
    {
        return [
            'missing closing parenthesis' => ['Doanh số 4.200.000 vnđ (2 B5, 1 dưỡng sáng da (tặng 1 mặt nạ)'],
            'gift only' => ['Doanh số 4.200.000 vnđ (tặng 2 B5)'],
            'missing explicit quantity' => ['Doanh số 4.200.000 vnđ (B5, 1 dưỡng sáng da (tặng 1 mặt nạ))'],
            'products outside detail' => ['Doanh số 4.200.000 vnđ (2 B5), thêm 1 dưỡng sáng da'],
            'gift included in stated count' => ['Doanh số 4.200.000 vnđ (3 B5 trong đó tặng 1 B5)'],
        ];
    }

    #[DataProvider('incompleteQuantities')]
    public function test_unclear_quantity_never_discards_declared_revenue_or_becomes_a_confirmed_partial(string $text): void
    {
        $totals = $this->calculate($text);
        $this->assertSame('4200000', $totals['revenue']['value']);
        $this->assertNull($totals['quantity']['value']);
        $this->assertSame('needs_confirmation', $totals['quantity']['status']);
    }
}
