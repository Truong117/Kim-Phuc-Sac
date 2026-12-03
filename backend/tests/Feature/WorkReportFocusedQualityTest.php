<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Services\AI\AiGatewayException;
use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportAnalysisProvider;
use App\Services\AI\WorkReportAnalysisWorker;
use App\Services\AI\WorkReportSnapshot;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WorkReportFocusedQualityTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AuthorizationSeeder::class);
        CarbonImmutable::setTestNow('2026-12-02 04:00:00 UTC');
        config(['work_report_ai.enabled' => true, 'work_report_ai.driver' => 'fake',
            'work_report_ai.use_daily_documents' => false]);
        Queue::fake();
        Http::preventStrayRequests();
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

    private function report(User $user, string $result): int
    {
        $membership = $user->organizationMemberships()->firstOrFail();
        $id = DB::table('daily_reports')->insertGetId(['organization_id' => $membership->organization_id,
            'user_id' => $user->id, 'report_date' => '2026-11-30', 'locked_at' => '2026-11-30 16:00:00',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('daily_report_items')->insert(['daily_report_id' => $id, 'content' => 'Bán hàng', 'result' => $result,
            'status' => 'BLOCKED', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function runFor(User $owner, string $start): WorkReportAnalysis
    {
        $id = $this->actingAs($owner, 'web')->postJson('/api/ai/work-report-analyses',
            ['start_date' => $start, 'end_date' => '2026-11-30'])->assertAccepted()->json('data.id');

        return WorkReportAnalysis::findOrFail($id);
    }

    public static function periods(): array
    {
        return ['day' => ['2026-11-30'], 'week' => ['2026-11-24'], 'month' => ['2026-11-01']];
    }

    #[DataProvider('periods')]
    public function test_provider_gets_scoped_frozen_sales_and_concise_decisions_remain_readable_without_extra_calls(string $start): void
    {
        $owner = $this->member('OWNER');
        $alice = $this->member('OFFICE_STAFF');
        $bob = $this->member('OFFICE_STAFF');
        $id = $this->report($alice, 'doanh số: 7.000.000 (khách M2: 4.500.000. kem đêm, kem ngày, mặt nạ, B5 và tặng 1 B5), (khách M5: 2.500.000. kem đêm, 1 dưỡng sáng và tặng 5 miếng mặt nạ)');
        $this->report($bob, 'BOB_PRIVATE Đã bán 10 sp; Doanh thu 1 triệu');
        $run = $this->runFor($owner, $start);
        DB::table('daily_report_items')->where('daily_report_id', $id)->update(['result' => 'Đã bán 99 sp; Doanh thu 99 triệu']);
        // Corrupt cached context to verify execution rebinds it from frozen sources.
        $aliceUnit = $run->units()->where('unit_key', 'like', 'employee:'.$alice->id.':%')->firstOrFail();
        $aliceUnit->update(['input' => [...$aliceUnit->input, 'sales_metrics' => ['revenue' => ['value' => '123']]]]);
        $inputs = [];
        $provider = \Mockery::mock(WorkReportAnalysisProvider::class);
        $provider->shouldReceive('analyze')->times(3)->andReturnUsing(function ($analysis, $unit, $input) use (&$inputs): array {
            $inputs[$unit->unit_key] = $input;

            return (new WorkReportAnalysisProvider)->analyze($analysis, $unit, $input);
        });
        $this->app->instance(WorkReportAnalysisProvider::class, $provider);
        $worker = app(WorkReportAnalysisWorker::class);
        foreach ($run->units()->where('unit_key', 'like', 'employee:%')->get() as $unit) {
            $worker->process($unit->id);
        }
        $worker->process($run->units()->where('unit_key', 'summary')->firstOrFail()->id);
        $this->assertSame('completed', $run->refresh()->status);
        $own = $inputs[$aliceUnit->unit_key];
        $this->assertSame('employee_period', $own['sales_scope']['kind']);
        $this->assertSame($alice->id, $own['sales_scope']['employee_id']);
        $this->assertSame('7000000', $own['sales_metrics']['revenue']['value']);
        $this->assertSame('confirmed', $own['sales_metrics']['revenue']['status']);
        $this->assertSame('needs_confirmation', $own['sales_metrics']['quantity']['status']);
        $this->assertArrayNotHasKey('issues', $own['sales_metrics']['quantity']);
        $this->assertStringNotContainsString('BOB_PRIVATE', json_encode($own));
        $this->assertSame('company_period', $inputs['summary']['sales_scope']['kind']);
        $this->assertSame('8000000', $inputs['summary']['sales_metrics']['revenue']['value']);
        $this->assertSame('complete', $inputs['summary']['source_scope']);
        $this->assertTrue($inputs['summary']['sales_scope']['independent_of_ai_coverage']);

        $queueCount = Queue::pushedJobs();
        $this->app['auth']->forgetGuards();
        $response = $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date='.$start.'&end_date=2026-11-30')
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sales_metrics.revenue.value', '7000000');
        $this->assertStringNotContainsString('BOB_PRIVATE', $response->getContent());
        $this->assertStringNotContainsString('8000000', $response->getContent());
        $this->assertSame($queueCount, Queue::pushedJobs());
        Http::assertNothingSent();
    }

    #[DataProvider('periods')]
    public function test_partial_ai_work_coverage_does_not_change_frozen_sales_scope(string $start): void
    {
        $owner = $this->member('OWNER');
        $alice = $this->member('OFFICE_STAFF');
        $bob = $this->member('OFFICE_STAFF');
        $this->report($alice, 'Đã bán 10 sp; Doanh thu 1 triệu');
        $this->report($bob, 'Đã bán 20 sp; Doanh thu 2 triệu');
        $run = $this->runFor($owner, $start);
        $summary = null;
        $provider = \Mockery::mock(WorkReportAnalysisProvider::class);
        $provider->shouldReceive('analyze')->times(3)->andReturnUsing(function ($analysis, $unit, $input) use ($bob, &$summary): array {
            if (($input['employee_id'] ?? null) === $bob->id) {
                throw new AiGatewayException('AI_TIMEOUT', 'Synthetic failure');
            }
            if ($unit->unit_key === 'summary') {
                $summary = $input;
            }

            return (new WorkReportAnalysisProvider)->analyze($analysis, $unit, $input);
        });
        $this->app->instance(WorkReportAnalysisProvider::class, $provider);
        $worker = app(WorkReportAnalysisWorker::class);
        foreach ($run->units()->where('unit_key', 'like', 'employee:%')->get() as $unit) {
            $worker->process($unit->id);
        }
        $worker->process($run->units()->where('unit_key', 'summary')->firstOrFail()->id);
        $this->assertSame('partial', $run->refresh()->status);
        $this->assertSame('partial', $summary['source_scope']);
        $this->assertSame(1, $summary['missing_units']);
        $this->assertSame('3000000', $summary['sales_metrics']['revenue']['value']);
        $this->assertSame('30', $summary['sales_metrics']['quantity']['value']);
        $this->assertTrue($summary['sales_scope']['independent_of_ai_coverage']);
        Http::assertNothingSent();
    }

    public function test_queued_legacy_contract_finishes_with_its_exact_prompt_and_is_not_reused_as_focused_output(): void
    {
        $owner = $this->member('OWNER');
        $this->report($this->member('OFFICE_STAFF'), 'Đã bán 10 sp; Doanh thu 1 triệu');
        $run = $this->runFor($owner, '2026-11-30');
        $config = [...$run->analysis_config, 'prompt_version' => 'work-report-v3.3',
            'instructions_hash' => '79a59ac604867fe701f893fd6815dcd6d9cb0e608e45615ea4e2e5a8e1f45e99'];
        $this->assertSame($config['instructions_hash'], hash('sha256', WorkReportAnalysisOutput::instructions($config)));
        $this->assertTrue(WorkReportAnalysisOutput::canExecute($config));
        $this->assertFalse(WorkReportAnalysisOutput::canExecute([...$config, 'instructions_hash' => hash('sha256', WorkReportAnalysisOutput::instructions())]));
        $run->update(['analysis_config' => $config, 'cache_key' => WorkReportSnapshot::hash([
            $run->snapshot['scope'], $run->snapshot['period'], $run->department_id, $run->source_hash, $config])]);
        foreach ($run->units()->get() as $unit) {
            $input = $unit->input;
            unset($input['report_style'], $input['sales_scope'], $input['sales_metrics']);
            $unit->update(['input' => $input]);
        }
        $provider = \Mockery::mock(WorkReportAnalysisProvider::class);
        $provider->shouldReceive('analyze')->times(2)->andReturnUsing(function ($analysis, $unit, $input): array {
            $this->assertArrayNotHasKey('report_style', $input);
            $this->assertArrayNotHasKey('sales_metrics', $input);
            $this->assertStringContainsString('Chỉ khi period.days=7:', WorkReportAnalysisOutput::instructions($analysis->analysis_config));

            return (new WorkReportAnalysisProvider)->analyze($analysis, $unit, $input);
        });
        $this->app->instance(WorkReportAnalysisProvider::class, $provider);
        $worker = app(WorkReportAnalysisWorker::class);
        $worker->process($run->units()->where('unit_key', 'like', 'employee:%')->firstOrFail()->id);
        $worker->process($run->units()->where('unit_key', 'summary')->firstOrFail()->id);
        $this->assertSame('completed', $run->refresh()->status);
        $this->getJson('/api/ai/work-report-analyses/'.$run->id)->assertOk()->assertJsonPath('data.prompt_version', 'work-report-v3.3');
        $current = $this->runFor($owner, '2026-11-30');
        $this->assertNotSame($run->id, $current->id);
        foreach ($current->units()->get() as $unit) {
            $this->assertArrayNotHasKey('_reused_from_unit_id', $unit->input);
        }
        Http::assertNothingSent();
    }
}
