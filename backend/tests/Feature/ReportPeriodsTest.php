<?php

namespace Tests\Feature;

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

class ReportPeriodsTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AuthorizationSeeder::class);
        CarbonImmutable::setTestNow('2026-12-01 04:00:00 UTC');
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
        $member = $this->createMembership($user);
        $this->attachRole($member['membership_id'], $this->createRole($role), true);

        return $user;
    }

    private function report(User $user, string $date, string $text): void
    {
        $member = $user->organizationMemberships()->firstOrFail();
        $id = DB::table('daily_reports')->insertGetId([
            'organization_id' => $member->organization_id, 'user_id' => $user->id,
            'report_date' => $date, 'locked_at' => $date.' 16:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('daily_report_items')->insert(['daily_report_id' => $id, 'content' => $text,
            'result' => '', 'status' => 'COMPLETED', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_calendar_and_custom_ranges_use_exact_dates_and_reuse_the_existing_paid_run(): void
    {
        $owner = $this->member('OWNER');
        $alice = $this->member('OFFICE_STAFF');
        $this->report($alice, '2026-10-01', 'FIRST_DAY');
        $this->report($alice, '2026-10-31', 'LAST_DAY');
        $this->report($alice, '2026-11-01', 'OUTSIDE_MONTH');
        $this->actingAs($owner, 'web');
        $input = ['start_date' => '2026-10-01', 'end_date' => '2026-10-31'];
        $first = $this->postJson('/api/ai/work-report-analyses', $input)->assertAccepted()
            ->assertJsonPath('data.period.days', 31)->assertJsonPath('data.period.start_date', '2026-10-01')
            ->assertJsonPath('data.work_counts.reports', 2)->json('data.id');
        $this->assertStringNotContainsString('OUTSIDE_MONTH', json_encode(WorkReportAnalysis::findOrFail($first)->snapshot));
        $this->postJson('/api/ai/work-report-analyses', $input)->assertAccepted()->assertJsonPath('data.id', $first);
        $this->getJson('/api/ai/work-report-analyses/preview?start_date=2026-10-20&end_date=2026-11-10')->assertOk()
            ->assertJsonPath('data.period.days', 22)->assertJsonPath('data.work_counts.reports', 2);
        foreach ([['start_date' => '2026-10-01', 'end_date' => '2026-11-01'],
            ['start_date' => '2026-11-20', 'end_date' => '2026-11-10'],
            ['start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'days' => 7],
            ['start_date' => '2026-12-01', 'end_date' => '2026-12-02']] as $bad) {
            $this->getJson('/api/ai/work-report-analyses/preview?'.http_build_query($bad))->assertUnprocessable();
        }
    }

    public function test_february_leap_year_range_and_no_padded_days(): void
    {
        CarbonImmutable::setTestNow('2024-03-02 04:00:00 UTC');
        $owner = $this->member('OWNER');
        $alice = $this->member('OFFICE_STAFF');
        $this->report($alice, '2024-02-29', 'LEAP_DAY');
        $this->actingAs($owner, 'web')->postJson('/api/ai/work-report-analyses', ['start_date' => '2024-02-01', 'end_date' => '2024-02-29'])
            ->assertAccepted()->assertJsonPath('data.period.days', 29)->assertJsonPath('data.work_counts.reports', 1);
    }

    public function test_personal_day_week_and_month_are_read_only_owner_projections_even_for_a_manager(): void
    {
        $owner = $this->member('OWNER');
        $alice = $this->member('OFFICE_STAFF');
        $bob = $this->member('OFFICE_STAFF');
        $this->report($alice, '2026-11-30', 'ALICE_ONLY');
        $this->report($bob, '2026-11-30', 'BOB_PRIVATE_SENTINEL');
        foreach (['2026-11-30', '2026-11-24', '2026-11-01'] as $start) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($owner, 'web')->postJson('/api/ai/work-report-analyses', ['start_date' => $start, 'end_date' => '2026-11-30'])->assertAccepted();
            $count = WorkReportAnalysis::count();
            $originalQueue = Queue::getFacadeRoot();
            Queue::fake();
            $this->app['auth']->forgetGuards();
            $response = $this->actingAs($alice, 'web')->getJson('/api/reports/my-summary?start_date='.$start.'&end_date=2026-11-30')
                ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.employee.employee_id', $alice->id);
            $this->assertStringNotContainsString('BOB_PRIVATE_SENTINEL', $response->getContent());
            $this->assertArrayNotHasKey('_analysis_id', $response->json('data'));
            $this->assertArrayNotHasKey('scope', $response->json('data'));
            $this->assertArrayNotHasKey('cost', $response->json('data'));
            $this->getJson('/api/reports/my-summary/periods')->assertOk();
            Queue::assertNothingPushed();
            Http::assertNothingSent();
            $this->assertSame($count, WorkReportAnalysis::count());
            Queue::swap($originalQueue);
        }
        $this->getJson('/api/reports/my-summary?start_date=2026-11-01&end_date=2026-11-30&user_id='.$bob->id)->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $own = $this->actingAs($owner, 'web')->getJson('/api/reports/my-summary?start_date=2026-11-01&end_date=2026-11-30')->assertOk();
        $this->assertStringNotContainsString('ALICE_ONLY', $own->getContent());
        $this->assertStringNotContainsString('BOB_PRIVATE_SENTINEL', $own->getContent());
    }

    public function test_staff_and_hr_cannot_open_ai_even_if_a_permission_was_added(): void
    {
        foreach (['OFFICE_STAFF', 'HR_MANAGER', 'DEPARTMENT_MANAGER'] as $code) {
            $user = $this->member($code);
            $role = $this->createRole($code);
            $this->grantPermission($role, $this->createPermission('reports.view'), 'ORGANIZATION');
            $this->grantPermission($role, $this->createPermission('ai.insights.view'), 'ORGANIZATION');
            $this->app['auth']->forgetGuards();
            $this->actingAs($user, 'web')->getJson('/api/ai/work-report-analyses/preview?end_date=2026-11-30&days=1')->assertForbidden();
            $this->getJson('/api/ai/work-report-analyses/history')->assertForbidden();
            $this->postJson('/api/ai/work-report-analyses', ['end_date' => '2026-11-30', 'days' => 1])->assertForbidden();
            $this->getJson('/api/ai/daily-documents?date=2026-11-30')->assertForbidden();
            $this->getJson('/api/reports/my-summary?start_date=2026-11-01&end_date=2026-11-30')->assertOk();
            $navigation = $this->getJson('/api/navigation')->assertOk();
            $this->assertNotContains('ai.insights', $navigation->json('items'));
        }
    }
}
