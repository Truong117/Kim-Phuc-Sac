<?php

namespace Tests\Feature;

use App\Models\DailyReportItem;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\AuthorizationFixtures;
use Tests\TestCase;
use ZipArchive;

class ReportedSalesMetricsTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AuthorizationSeeder::class);
        CarbonImmutable::setTestNow('2026-12-02 04:00:00 UTC');
        Http::preventStrayRequests();
        config(['work_report_ai.enabled' => true, 'work_report_ai.driver' => 'fake',
            'work_report_ai.use_daily_documents' => false, 'work_report_ai.queue_connection' => 'sync']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $membership = $this->createMembership($user);
        $this->attachRole($membership['membership_id'], $this->createRole($role), true);

        return $user;
    }

    private function report(User $user, string $date, string $text, bool $locked = true): int
    {
        $member = $user->organizationMemberships()->firstOrFail();
        $id = DB::table('daily_reports')->insertGetId(['organization_id' => $member->organization_id,
            'user_id' => $user->id, 'report_date' => $date, 'locked_at' => $locked ? $date.' 16:00:00' : '2026-12-03 16:00:00',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('daily_report_items')->insert(['daily_report_id' => $id, 'content' => 'Bán hàng', 'result' => $text,
            'status' => 'COMPLETED', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_all_period_previews_calculate_locked_sources_without_any_ai_call_or_run(): void
    {
        $admin = $this->member('ADMIN');
        $alice = $this->member('OFFICE_STAFF');
        $bob = $this->member('OFFICE_STAFF');
        $this->report($alice, '2026-10-31', 'Đã bán 99 sp; Doanh thu 99 triệu');
        $this->report($alice, '2026-11-01', 'Đã bán 10 sp; Doanh thu 1,5 triệu');
        $this->report($bob, '2026-11-02', 'Đã bán 20 sản phẩm; Doanh thu 500.000 đồng');
        $this->report($alice, '2026-11-30', 'Đã bán 5 sp; Doanh thu 1 triệu');
        $this->report($bob, '2026-11-29', 'Đã bán 50 sp; Doanh thu 50 triệu', false);
        Queue::fake();
        config(['work_report_ai.enabled' => false]);
        foreach ([['2026-11-01', '2026-11-01', '1500000', '10'], ['2026-11-01', '2026-11-07', '2000000', '30'],
            ['2026-11-01', '2026-11-30', '3000000', '35']] as [$start, $end, $money, $quantity]) {
            $this->actingAs($admin, 'web')->getJson('/api/ai/work-report-analyses/preview?start_date='.$start.'&end_date='.$end)
                ->assertOk()->assertJsonPath('data.sales_metrics.revenue.value', $money)
                ->assertJsonPath('data.sales_metrics.quantity.value', $quantity);
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame(0, WorkReportAnalysis::count());
    }

    public function test_personal_totals_are_available_before_ai_and_never_include_other_people_or_unlocked_reports(): void
    {
        $alice = $this->member('OFFICE_STAFF');
        $bob = $this->member('OFFICE_STAFF');
        $this->report($alice, '2026-11-01', 'Đã bán 10 sp; Doanh thu 1,5 triệu');
        $this->report($alice, '2026-11-30', 'Đã bán 5 sản phẩm; Doanh thu 1 triệu');
        $this->report($alice, '2026-11-29', 'Đã bán 50 sp; Doanh thu 50 triệu', false);
        $this->report($bob, '2026-11-01', 'BOB_PRIVATE: Đã bán 20 sp; Doanh thu 9 triệu');
        Queue::fake();
        $response = $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date=2026-11-01&end_date=2026-11-30')
            ->assertOk()->assertJsonPath('data.status', 'not_analyzed')
            ->assertJsonPath('data.sales_metrics.revenue.value', '2500000')
            ->assertJsonPath('data.sales_metrics.quantity.value', '15');
        $this->assertStringNotContainsString('BOB_PRIVATE', $response->getContent());
        $this->assertStringNotContainsString('9000000', $response->getContent());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame(0, WorkReportAnalysis::count());
    }

    public function test_declared_revenue_is_independent_of_product_quantity_clarifications(): void
    {
        $admin = $this->member('ADMIN');
        $alice = $this->member('OFFICE_STAFF');
        $this->report($alice, '2026-11-01', 'doanh số 4.800.000 (2 dưỡng sáng, 2 B5, tặng 1 dưỡng sáng và 3 miếng mặt nạ)');
        $this->report($alice, '2026-11-02', 'doanh số: 7.000.000 (khách M2: 4.500.000. kem đêm, kem ngày, mặt nạ, B5 và tặng 1 B5), (khách M5: 2.500.000. kem đêm, 1 dưỡng sáng và tặng 5 miếng mặt nạ)');
        Queue::fake();
        $this->actingAs($admin, 'web')->getJson('/api/ai/work-report-analyses/preview?start_date=2026-11-02&end_date=2026-11-02')->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '7000000')
            ->assertJsonPath('data.sales_metrics.revenue.status', 'confirmed')
            ->assertJsonPath('data.sales_metrics.quantity.status', 'needs_confirmation')
            ->assertJsonPath('data.sales_metrics.quantity.value', null);
        $this->app['auth']->forgetGuards();
        $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date=2026-11-01&end_date=2026-11-30')->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '11800000')
            ->assertJsonPath('data.sales_metrics.quantity.value', null)
            ->assertJsonPath('data.sales_metrics.quantity.breakdown.0.value', '4');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_parenthesized_purchases_without_a_total_keep_revenue_in_all_periods_without_ai(): void
    {
        CarbonImmutable::setTestNow('2027-01-02 04:00:00 UTC');
        $admin = $this->member('ADMIN');
        $alice = $this->member('SALES_STAFF');
        $this->report($alice, '2026-12-10', 'doanh số ( 1.250.000 vnđ mua 1 B5), ( 600.000 vnđ mua 1 hộp mặt nạ NMN)');
        Queue::fake();
        config(['work_report_ai.enabled' => false]);
        foreach ([['2026-12-10', '2026-12-10'], ['2026-12-06', '2026-12-12'], ['2026-12-01', '2026-12-31']] as [$start, $end]) {
            $this->actingAs($admin, 'web')->getJson('/api/ai/work-report-analyses/preview?start_date='.$start.'&end_date='.$end)
                ->assertOk()->assertJsonPath('data.sales_metrics.revenue.status', 'confirmed')
                ->assertJsonPath('data.sales_metrics.revenue.value', '1850000')
                ->assertJsonPath('data.sales_metrics.quantity.status', 'needs_confirmation');
            $this->app['auth']->forgetGuards();
            $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date='.$start.'&end_date='.$end)
                ->assertOk()->assertJsonPath('data.sales_metrics.revenue.value', '1850000');
            $this->app['auth']->forgetGuards();
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame(0, WorkReportAnalysis::count());
    }

    public function test_saved_weekly_run_and_word_read_purchase_groups_from_frozen_source(): void
    {
        CarbonImmutable::setTestNow('2026-12-14 04:00:00 UTC');
        $admin = $this->member('ADMIN');
        $alice = $this->member('SALES_STAFF');
        $id = $this->report($alice, '2026-12-10', 'doanh số ( 1.250.000 vnđ mua 1 B5), ( 600.000 vnđ mua 1 hộp mặt nạ NMN)');
        $this->actingAs($admin, 'web');
        $run = $this->postJson('/api/ai/work-report-analyses', ['start_date' => '2026-12-06', 'end_date' => '2026-12-12'])
            ->assertAccepted()->assertJsonPath('data.sales_metrics.revenue.value', '1850000')->json('data.id');
        DailyReportItem::query()->where('daily_report_id', $id)->update(['result' => 'Doanh số 9.000.000 vnđ (1 B5)']);
        $this->getJson('/api/ai/work-report-analyses/'.$run)->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '1850000');
        $response = $this->get('/api/ai/work-report-analyses/'.$run.'/word?mode=summary')->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Tổng doanh thu đã báo cáo: 1.850.000 đồng', $xml);
        $this->assertStringNotContainsString('Tổng doanh thu đã báo cáo: 9.000.000', $xml);
        Http::assertNothingSent();
    }

    private function retailReport(User $user): int
    {
        $id = $this->report($user, '2026-12-02', 'Doanh số 4.200.000 vnđ (2 điều trị, 1 dưỡng sáng da, tặng 1 dưỡng sáng da)');
        DB::table('daily_report_items')->insert(['daily_report_id' => $id, 'content' => 'Bán hàng',
            'result' => 'Doanh số 10.800.000 vnđ (3 B5, 3 căng bóng, 3 dưỡng sáng (tặng mỗi thứ 1 loại và 5 miếng mặt nạ))',
            'status' => 'COMPLETED', 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_distinct_retail_sales_are_correct_in_all_period_previews_and_personal_summary_without_ai(): void
    {
        CarbonImmutable::setTestNow('2027-01-02 04:00:00 UTC');
        $admin = $this->member('ADMIN');
        $alice = $this->member('OFFICE_STAFF');
        $this->retailReport($alice);
        Queue::fake();
        config(['work_report_ai.enabled' => false]);
        foreach ([['2026-12-02', '2026-12-02'], ['2026-11-29', '2026-12-05'], ['2026-12-01', '2026-12-31']] as [$start, $end]) {
            $this->actingAs($admin, 'web')->getJson('/api/ai/work-report-analyses/preview?start_date='.$start.'&end_date='.$end)->assertOk()
                ->assertJsonPath('data.sales_metrics.revenue.value', '15000000')
                ->assertJsonPath('data.sales_metrics.quantity.value', '12')
                ->assertJsonPath('data.sales_metrics.revenue.source_report_count', 1);
            $this->app['auth']->forgetGuards();
            $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date='.$start.'&end_date='.$end)->assertOk()
                ->assertJsonPath('data.sales_metrics.revenue.value', '15000000')
                ->assertJsonPath('data.sales_metrics.quantity.value', '12');
            $this->app['auth']->forgetGuards();
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame(0, WorkReportAnalysis::count());
    }

    public function test_saved_weekly_run_and_word_recalculate_retail_totals_from_frozen_items(): void
    {
        CarbonImmutable::setTestNow('2027-01-02 04:00:00 UTC');
        $admin = $this->member('ADMIN');
        $alice = $this->member('OFFICE_STAFF');
        $id = $this->retailReport($alice);
        $this->actingAs($admin, 'web');
        $run = $this->postJson('/api/ai/work-report-analyses', ['start_date' => '2026-11-29', 'end_date' => '2026-12-05'])->assertAccepted()
            ->assertJsonPath('data.sales_metrics.revenue.value', '15000000')->assertJsonPath('data.sales_metrics.quantity.value', '12')->json('data.id');
        DailyReportItem::query()->where('daily_report_id', $id)->where('sort_order', 2)->update(['result' => 'Doanh số 1.000.000 vnđ (1 B5)']);
        $this->getJson('/api/ai/work-report-analyses/'.$run)->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '15000000')->assertJsonPath('data.sales_metrics.quantity.value', '12');
        $response = $this->get('/api/ai/work-report-analyses/'.$run.'/word?mode=summary')->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Tổng doanh thu đã báo cáo: 15.000.000 đồng', $xml);
        $this->assertStringContainsString('Tổng số lượng đã bán: 12 sản phẩm', $xml);
        Http::assertNothingSent();
    }

    public function test_saved_run_and_word_use_the_frozen_sales_sources_and_do_not_repeat_ai_figures(): void
    {
        $admin = $this->member('ADMIN');
        $alice = $this->member('OFFICE_STAFF');
        $id = $this->report($alice, '2026-11-01', 'Đã bán 10 sp; Doanh thu 1,5 triệu');
        $this->actingAs($admin, 'web');
        $run = $this->postJson('/api/ai/work-report-analyses', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertAccepted()->assertJsonPath('data.sales_metrics.revenue.value', '1500000')->json('data.id');
        $this->postJson('/api/ai/work-report-analyses', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertAccepted()->assertJsonPath('data.id', $run);
        DailyReportItem::query()->where('daily_report_id', $id)->update(['result' => 'Đã bán 20 sp; Doanh thu 2 triệu']);
        $this->getJson('/api/ai/work-report-analyses/'.$run)->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '1500000');
        $this->getJson('/api/ai/work-report-analyses/preview?start_date=2026-11-01&end_date=2026-11-30')->assertOk()
            ->assertJsonPath('data.sales_metrics.revenue.value', '2000000');
        $response = $this->get('/api/ai/work-report-analyses/'.$run.'/word?mode=summary')->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Tổng doanh thu đã báo cáo: 1.500.000 đồng', $xml);
        $this->assertStringContainsString('Tổng số lượng đã bán: 10 sản phẩm', $xml);
        $this->assertStringNotContainsString('Tổng doanh thu đã báo cáo: 2.000.000', $xml);
        Http::assertNothingSent();
    }
}
