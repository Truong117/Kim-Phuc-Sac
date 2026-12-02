<?php

namespace Tests\Unit;

use App\Services\AI\ReportedSalesNumber;
use App\Services\AI\ReportedSalesTotals;
use PHPUnit\Framework\TestCase;

class ReportedSalesTotalsTest extends TestCase
{
    private function report(int $id, string $date, string $content, string $result = '', int $employee = 1): array
    {
        return ['report_id' => $id, 'date' => $date, 'employee_id' => $employee,
            'items' => [['item_id' => $id * 10, 'content' => $content, 'result' => $result, 'note' => '', 'status' => 'COMPLETED']]];
    }

    private function totals(array $reports, string $start = '2026-11-01', string $end = '2026-11-30'): array
    {
        return ReportedSalesTotals::calculate($reports, ['start_date' => $start, 'end_date' => $end])['total'];
    }

    public function test_money_and_decimal_quantities_use_exact_arithmetic_and_reject_ambiguous_numbers(): void
    {
        foreach ([['1.500.000', 1, 1500000], ['1,5', 1000000, 1500000], ['0,1', 1000000, 100000],
            ['1,000,000', 1, 1000000], ['0', 1, 0], ['1,000', 1, null], ['-5', 1, null],
            ['1,25', 1, null], ['999999999999999999', 1, null], ['1e6', 1, null], ['NaN', 1, null]] as [$raw, $scale, $expected]) {
            $this->assertSame($expected, ReportedSalesNumber::parse($raw, $scale), $raw);
        }
        $this->assertSame('0.3', ReportedSalesNumber::value(100000 + 200000, 1000000));
    }

    public function test_day_week_month_and_company_totals_use_the_same_source_dates_and_units(): void
    {
        $reports = [$this->report(1, '2026-10-31', 'Bán hàng', 'Đã bán 99 sp; Doanh thu 99 triệu'),
            $this->report(2, '2026-11-01', 'Bán hàng', 'Đã bán 10 sp; Doanh thu hôm nay: 1,5 triệu'),
            $this->report(3, '2026-11-02', 'Bán hàng', 'Đã bán 20 sản phẩm; Doanh thu hôm nay: 500.000 đồng', 2),
            $this->report(4, '2026-11-30', 'Bán hàng', 'Đã bán 5 sp; Doanh thu hôm nay: 1 triệu')];
        foreach ([['2026-11-01', '2026-11-01', '1500000', '10'], ['2026-11-01', '2026-11-07', '2000000', '30'],
            ['2026-11-01', '2026-11-30', '3000000', '35']] as [$start, $end, $money, $quantity]) {
            $totals = $this->totals($reports, $start, $end);
            $this->assertSame($money, $totals['revenue']['value']);
            $this->assertSame($quantity, $totals['quantity']['value']);
            $this->assertSame('confirmed', $totals['revenue']['status']);
        }
        $byPerson = ReportedSalesTotals::calculate($reports, ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']);
        $this->assertSame('2500000', $byPerson['employees'][1]['revenue']['value']);
        $this->assertSame('500000', $byPerson['employees'][2]['revenue']['value']);
    }

    public function test_identical_source_is_only_read_once_and_explicit_day_totals_supersede_order_lines(): void
    {
        $day = $this->report(1, '2026-11-02', 'Doanh thu hôm nay', '1.100.000 đồng');
        $reports = [$day, $day, $this->report(2, '2026-11-02', 'Doanh thu từ đơn DH001', '500.000 đồng'),
            $this->report(3, '2026-11-02', 'Doanh thu từ đơn DH002', '600.000 đồng')];
        $this->assertSame('1100000', $this->totals($reports)['revenue']['value']);
        $reports[0]['items'][0]['result'] = '900.000 đồng';
        $this->assertNull($this->totals($reports)['revenue']['value']);
    }

    public function test_repeated_order_across_people_and_days_is_not_counted_twice_or_shown_as_confirmed(): void
    {
        $reports = [$this->report(1, '2026-11-02', 'Đơn DH001', 'Đã bán 2 chai; Doanh thu 500.000 đồng'),
            $this->report(2, '2026-11-03', 'Đơn DH001', 'Đã bán 2 chai; Doanh thu 500.000 đồng', 2)];
        $totals = $this->totals($reports);
        foreach (['revenue', 'quantity'] as $metric) {
            $this->assertSame('needs_confirmation', $totals[$metric]['status']);
            $this->assertNull($totals[$metric]['value']);
            $this->assertSame('duplicate_order', $totals[$metric]['issues'][0]['reason']);
        }
    }

    public function test_cumulative_refunds_scope_mismatch_and_foreign_currency_require_source_review(): void
    {
        foreach ([['Lũy kế doanh thu tháng', '5 triệu'], ['Doanh thu hôm nay', '20 USD'],
            ['Doanh thu ngày 01/11', '500.000 đồng'], ['Doanh thu toàn công ty', '2 triệu'],
            ['Doanh thu', '-100.000 đồng'], ['Doanh thu', 'âm 100.000 đồng'],
            ['Doanh thu', '(100.000 đồng)'], ['Doanh thu tăng', '1 triệu'], ['Tăng doanh thu', '1 triệu'], ['Doanh thu', '1tr5'], ['Doanh thu', 'khoảng 2 triệu'],
            ['Doanh thu', 'từ 1 đến 2 triệu'], ['Doanh thu', '100'],
            ['Đơn DH001 đã hủy - Doanh thu', '200.000 đồng'], ['Doanh thu hoàn trả', '200.000 đồng']] as [$title, $text]) {
            $totals = $this->totals([$this->report(1, '2026-11-02', $title, $text)]);
            $this->assertSame('needs_confirmation', $totals['revenue']['status'], $title);
            $this->assertNull($totals['revenue']['value'], $title);
        }
    }

    public function test_unknown_is_not_zero_and_orders_or_work_outputs_are_not_sold_products(): void
    {
        $empty = $this->totals([$this->report(1, '2026-11-02', 'Chỉnh sửa ảnh', 'Hoàn thiện 10 sản phẩm')]);
        $this->assertSame('not_reported', $empty['quantity']['status']);
        $this->assertNull($empty['revenue']['value']);
        $orders = $this->totals([$this->report(1, '2026-11-02', 'Chốt đơn', 'Chốt 10 đơn hàng')]);
        $this->assertNull($orders['quantity']['value']);
        $zero = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Không phát sinh doanh thu; Bán 0 sp')]);
        $this->assertSame('0', $zero['revenue']['value']);
        $this->assertSame('0', $zero['quantity']['value']);
        $plan = $this->totals([$this->report(1, '2026-11-02', 'Kế hoạch bán hàng', 'Dự kiến bán 10 sp, doanh thu 1 triệu')]);
        $this->assertNull($plan['revenue']['value']);
        $this->assertNull($plan['quantity']['value']);
    }

    public function test_unit_aliases_are_normalized_but_containers_are_never_guessed_as_products(): void
    {
        $totals = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Bán 10 sp'),
            $this->report(2, '2026-11-03', 'Bán hàng', 'Bán 20 sản phẩm')]);
        $this->assertSame('30', $totals['quantity']['value']);
        $mixed = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Bán 10 chai'),
            $this->report(2, '2026-11-03', 'Bán hàng', 'Bán 2 thùng')]);
        $this->assertNull($mixed['quantity']['value']);
        $this->assertCount(2, $mixed['quantity']['breakdown']);
        $decimal = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Bán 0,1 kg'),
            $this->report(2, '2026-11-03', 'Bán hàng', 'Bán 0,2 kg')]);
        $this->assertSame('0.3', $decimal['quantity']['value']);
    }

    public function test_prices_and_marketing_products_do_not_become_reported_sales(): void
    {
        $marketing = $this->totals([$this->report(1, '2026-11-02', 'Thiết kế nội dung bán hàng', 'Hoàn thiện 10 sản phẩm')]);
        $this->assertSame('not_reported', $marketing['quantity']['status']);
        $sale = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Đã bán 5 chai; Đơn giá 100k; Tồn kho 20 chai; Tặng 3 chai')]);
        $this->assertSame('5', $sale['quantity']['value']);
        $this->assertNull($sale['revenue']['value']);
        $priced = $this->totals([$this->report(1, '2026-11-02', 'Doanh thu', 'Bán 5 chai giá 100k')]);
        $this->assertNull($priced['revenue']['value']);
    }

    public function test_real_report_examples_keep_declared_revenue_and_exclude_gifts_from_sold_products(): void
    {
        $first = $this->report(1, '2026-11-02', '- Bán hàng', 'doanh số 4.800.000 (2 dưỡng sáng, 2 B5, tặng 1 dưỡng sáng và 3 miếng mặt nạ)');
        $totals = $this->totals([$first]);
        $this->assertSame('4800000', $totals['revenue']['value']);
        $this->assertSame('4', $totals['quantity']['value']);
        $second = $this->report(2, '2026-11-03', '- Bán hàng', 'doanh số: 7.000.000 (khách M2: 4.500.000. kem đêm, kem ngày, mặt nạ, B5 và tặng 1 B5), (khách M5: 2.500.000. kem đêm, 1 dưỡng sáng và tặng 5 miếng mặt nạ)');
        $totals = $this->totals([$second]);
        $this->assertSame('7000000', $totals['revenue']['value']);
        $this->assertSame('confirmed', $totals['revenue']['status']);
        $this->assertNull($totals['quantity']['value']);
        $this->assertSame('product_quantity', $totals['quantity']['issues'][0]['reason']);
        $combined = $this->totals([$first, $second]);
        $this->assertSame('11800000', $combined['revenue']['value']);
        $this->assertNull($combined['quantity']['value']);
        $this->assertSame('4', $combined['quantity']['breakdown'][0]['value']);
    }

    public function test_customer_consultation_codes_are_not_sales_counts_or_amounts(): void
    {
        foreach ([['- Tư vấn làm da nám, chăm sóc và hướng dẫn khách tại nhà zalo 029', 'M2,M3,M1'],
            ['- Tư vấn sản phẩm khách page KPS', 'A06'], ['- Tư vấn và bán sản phẩm cho khách', 'M7']] as [$title,$result]) {
            $totals = $this->totals([$this->report(1, '2026-11-02', $title, $result)]);
            $this->assertNull($totals['revenue']['value']);
            $this->assertNull($totals['quantity']['value']);
        }
    }

    public function test_identifiers_and_explicitly_unknown_components_do_not_become_confirmed_totals(): void
    {
        $id = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Mã hàng ABC10sp')]);
        $this->assertNull($id['quantity']['value']);
        $partial = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Doanh thu sản phẩm A: 500k; Doanh thu sản phẩm B: chưa chốt')]);
        $this->assertNull($partial['revenue']['value']);
        $this->assertSame('needs_confirmation', $partial['revenue']['status']);
        $counts = $this->totals([$this->report(1, '2026-11-02', 'Chốt đơn', '10sp'), $this->report(2, '2026-11-03', 'Chốt đơn', '10sp')]);
        $this->assertSame('20', $counts['quantity']['value']);
    }

    public function test_multiple_unscoped_values_do_not_silently_drop_or_invent_a_total(): void
    {
        $money = $this->totals([$this->report(1, '2026-11-02', 'Doanh thu sản phẩm A', '500k'),
            $this->report(2, '2026-11-02', 'Doanh thu sản phẩm B', '600k')]);
        $this->assertNull($money['revenue']['value']);
        $products = $this->totals([$this->report(1, '2026-11-02', 'Bán hàng', 'Bán A 10 sp; Bán B 10 sp')]);
        $this->assertNull($products['quantity']['value']);
        $both = $this->totals([$this->report(1, '2026-11-02', 'Doanh thu', 'Đơn DH001 500k và đơn DH002 500k')]);
        $this->assertNull($both['revenue']['value']);
    }
}
