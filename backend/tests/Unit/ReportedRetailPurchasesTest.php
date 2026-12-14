<?php

namespace Tests\Unit;

use App\Services\AI\ReportedSalesExtractor;
use App\Services\AI\ReportedSalesTotals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReportedRetailPurchasesTest extends TestCase
{
    private function totals(string $text, string $content = 'Bán hàng'): array
    {
        return ReportedSalesTotals::calculate([[
            'employee_id' => 1, 'report_id' => 10, 'date' => '2026-12-10',
            'items' => [['item_id' => 100, 'content' => $content, 'result' => $text, 'note' => '']],
        ]], ['start_date' => '2026-12-10', 'end_date' => '2026-12-10'])['total'];
    }

    public function test_exact_production_text_preserves_revenue_and_original_evidence(): void
    {
        $text = 'doanh số ( 1.250.000 vnđ mua 1 B5), ( 600.000 vnđ mua 1 hộp mặt nạ NMN)';
        $total = $this->totals($text);
        $this->assertSame('1850000', $total['revenue']['value']);
        $this->assertSame('confirmed', $total['revenue']['status']);
        // A box and an individual product cannot be silently converted into 2 products.
        $this->assertSame('needs_confirmation', $total['quantity']['status']);
        $this->assertSame($text, $total['quantity']['issues'][0]['quote']);
        $facts = ReportedSalesExtractor::item(['employee_id' => 1, 'report_id' => 10, 'date' => '2026-12-10'],
            ['item_id' => 100, 'content' => 'Bán hàng', 'result' => $text, 'note' => '']);
        foreach ($facts as $fact) {
            $this->assertSame($text, $fact['quote']);
        }
    }

    public function test_product_names_do_not_imply_quantity_but_clear_revenue_remains(): void
    {
        $total = $this->totals('Doanh số (1.250.000 vnđ mua B5), (600.000 vnđ mua mặt nạ NMN)');
        $this->assertSame('1850000', $total['revenue']['value']);
        $this->assertSame('needs_confirmation', $total['quantity']['status']);
        $this->assertNull($total['quantity']['value']);
    }

    public function test_currency_scales_gifts_and_identical_product_quantities_use_existing_rules(): void
    {
        $total = $this->totals('Doanh thu: (1,25 triệu mua 1 B5 (tặng 1 B5)); (600 nghìn mua 2 mặt nạ NMN)');
        $this->assertSame('1850000', $total['revenue']['value']);
        $this->assertSame('3', $total['quantity']['value']);
        $this->assertSame('sản phẩm', $total['quantity']['unit']);
    }

    #[DataProvider('uncertainSources')]
    public function test_uncertain_groups_do_not_become_confirmed_revenue(string $text, string $content = 'Bán hàng'): void
    {
        $total = $this->totals($text, $content);
        $this->assertSame('needs_confirmation', $total['revenue']['status']);
        $this->assertNull($total['revenue']['value']);
    }

    public static function uncertainSources(): array
    {
        return [
            'repeated identical purchase' => ['Doanh số (1.250.000 vnđ mua 1 B5), (1.250.000 vnđ mua 1 B5)'],
            'group total is not another purchase' => ['Doanh số (1.250.000 vnđ mua 1 B5), (tổng 1.850.000 vnđ)'],
            'unparsed money after groups' => ['Doanh số (1.250.000 vnđ mua 1 B5), (600.000 vnđ mua 1 mặt nạ), tổng 1.850.000 vnđ'],
            'price is not purchase revenue' => ['Doanh số (1.250.000 vnđ giá 1 B5), (600.000 vnđ mua 1 mặt nạ)'],
            'currency cannot be inferred' => ['Doanh số (1.250.000 mua 1 B5), (600.000 vnđ mua 1 mặt nạ)'],
            'foreign currency' => ['Doanh số (50 USD mua 1 B5), (600.000 vnđ mua 1 mặt nạ)'],
            'unbalanced groups' => ['Doanh số (1.250.000 vnđ mua 1 B5), (600.000 vnđ mua 1 mặt nạ'],
            'cumulative context' => ['Doanh số (1.250.000 vnđ mua 1 B5), (600.000 vnđ mua 1 mặt nạ)', 'Bán hàng lũy kế từ đầu tháng'],
            'overflow' => ['Doanh số (9000000000000000 vnđ mua 1 B5), (1 vnđ mua 1 mặt nạ)'],
        ];
    }

    public function test_existing_declared_total_is_not_added_to_customer_breakdown(): void
    {
        $total = $this->totals('Doanh số 1.850.000 vnđ (khách M2: 1.250.000 vnđ. 1 B5), (khách M5: 600.000 vnđ. 1 mặt nạ NMN)');
        $this->assertSame('1850000', $total['revenue']['value']);
    }
}
