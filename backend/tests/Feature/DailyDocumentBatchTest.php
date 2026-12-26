<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Jobs\GenerateDailyReportDocument;
use App\Models\DailyReport;
use App\Models\DailyReportAiDocument;
use App\Models\User;
use App\Services\AI\Daily\DailyDocumentService;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class DailyDocumentBatchTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AuthorizationSeeder::class);
        config(['daily_report_ai.enabled' => true, 'daily_report_ai.driver' => 'fake']);
        CarbonImmutable::setTestNow('2026-11-03 12:00:00 UTC');
        Queue::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function member(string $role = 'OWNER', ?int $department = null, string $organization = 'KPS'): User
    {
        $user = User::factory()->create();
        $member = $this->createMembership($user, departmentId: $department, organizationCode: $organization);
        $this->attachRole($member['membership_id'], (int) DB::table('roles')->where('code', $role)->value('id'), true);

        return $user->fresh();
    }

    private function report(User $user, string $date = '2026-11-02', bool $locked = true, string $content = 'Công việc mẫu'): DailyReport
    {
        $member = $user->organizationMemberships()->firstOrFail();
        $report = DailyReport::create(['organization_id' => $member->organization_id, 'user_id' => $user->id,
            'department_id' => $member->department_id, 'report_date' => $date,
            'locked_at' => $locked ? now()->subHour() : now()->addDay(), 'next_day_plan' => 'Kế hoạch tiếp theo']);
        $report->items()->create(['content' => $content, 'result' => 'Hoàn thành 2 ảnh', 'status' => 'COMPLETED', 'sort_order' => 1]);

        return $report;
    }

    public function test_one_request_processes_every_page_and_repeated_clicks_reuse_documents_without_duplicate_jobs(): void
    {
        $owner = $this->member();
        for ($i = 0; $i < 30; $i++) {
            $this->report($this->member('OFFICE_STAFF'));
        }
        $this->actingAs($owner)->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02', 'employee_ids' => [99999]])
            ->assertAccepted()->assertJsonPath('data.total', 30)->assertJsonPath('data.created', 30);
        $this->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])
            ->assertAccepted()->assertJsonPath('data.created', 0)->assertJsonPath('data.reused', 30);
        Queue::assertPushed(GenerateDailyReportDocument::class, 30);
        $this->assertDatabaseCount('daily_report_ai_documents', 30);
        foreach (DailyReportAiDocument::orderBy('id')->limit(26)->get() as $document) {
            foreach ($document->units as $unit) {
                app()->call([new GenerateDailyReportDocument($unit->id), 'handle']);
            }
        }
        $this->getJson('/api/ai/daily-documents?date=2026-11-02&page=2')->assertOk()
            ->assertJsonCount(5, 'data.reports')->assertJsonPath('data.company_scope', true)
            ->assertJsonPath('data.summary.total', 30)->assertJsonPath('data.summary.completed', 26)
            ->assertJsonPath('data.summary.processing', 4);
        Http::assertNothingSent();
    }

    public function test_batch_respects_date_lock_organization_and_intersection_of_permission_scopes(): void
    {
        $owner = $this->member();
        $org = $owner->organizationMemberships()->firstOrFail()->organization_id;
        $department = DB::table('departments')->insertGetId(['organization_id' => $org, 'code' => 'BATCH', 'name' => 'Batch department', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $viewer = User::factory()->create();
        $membership = $this->createMembership($viewer, departmentId: $department);
        $role = $this->createRole('ADMIN');
        DB::table('role_permissions')->where('role_id', $role)->delete();
        $this->attachRole($membership['membership_id'], $role, true);
        $this->grantPermission($role, $this->createPermission('reports.view'), DataScope::ORGANIZATION->value);
        $this->grantPermission($role, $this->createPermission('ai.insights.view'), DataScope::DEPARTMENT->value);
        $staff = $this->member('OFFICE_STAFF', $department);
        $allowed = $this->report($staff);
        $this->report($staff, '2026-11-01');
        $this->report($staff, '2026-11-03', false);
        $this->report($owner);
        $this->report($this->member('OFFICE_STAFF', organization: 'OTHER'));
        $this->actingAs($viewer)->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])
            ->assertAccepted()->assertJsonPath('data.total', 1);
        $this->assertDatabaseHas('daily_report_ai_documents', ['daily_report_id' => $allowed->id]);
        $this->assertDatabaseCount('daily_report_ai_documents', 1);
        $this->getJson('/api/ai/daily-documents?date=2026-11-02')->assertOk()->assertJsonPath('data.company_scope', false);
    }

    public function test_batch_rolls_back_every_new_document_and_dispatch_if_a_later_source_exceeds_limits(): void
    {
        $owner = $this->member();
        $this->report($owner);
        $this->report($this->member('OFFICE_STAFF'), content: str_repeat('Rất dài ', 1000));
        config(['daily_report_ai.unit_bytes' => 1000]);
        $this->actingAs($owner)->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertUnprocessable();
        $this->assertDatabaseCount('daily_report_ai_documents', 0);
        $this->assertDatabaseCount('daily_report_ai_units', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_existing_failed_parts_are_not_silently_retried_by_the_create_batch(): void
    {
        $owner = $this->member();
        $report = $this->report($owner);
        $this->actingAs($owner)->postJson('/api/ai/daily-documents/reports/'.$report->id)->assertAccepted();
        $document = DailyReportAiDocument::firstOrFail();
        $document->update(['status' => 'failed']);
        $document->units()->first()->update(['status' => 'failed', 'attempts' => 1, 'error_code' => 'AI_OUTCOME_UNKNOWN']);
        Queue::fake();
        $this->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])
            ->assertAccepted()->assertJsonPath('data.reused', 1)->assertJsonPath('data.failed', 1);
        Queue::assertNothingPushed();
        $this->assertSame(1, $document->units()->first()->attempts);
    }

    public function test_invalid_disabled_and_unauthorized_requests_do_not_enqueue_work(): void
    {
        $this->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertUnauthorized();
        $this->actingAs($this->member('OFFICE_STAFF'))->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertForbidden();
        $this->actingAs($this->member())->postJson('/api/ai/daily-documents/batch', ['date' => 'wrong'])->assertUnprocessable();
        config(['daily_report_ai.enabled' => false]);
        $this->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_budget_recovery_requires_manager_valid_date_and_a_bounded_list_of_distinct_document_ids(): void
    {
        $route = '/api/ai/daily-documents/recover-budget';
        $payload = ['date' => '2026-11-02', 'document_ids' => [1]];
        $this->postJson($route, $payload)->assertUnauthorized();
        $this->actingAs($this->member('OFFICE_STAFF'))->postJson($route, $payload)->assertForbidden();
        $this->actingAs($this->member());
        foreach ([['date' => 'invalid'], ['document_ids' => []], ['document_ids' => [1, 1]], ['document_ids' => range(1, 26)]] as $change) {
            $this->postJson($route, [...$payload, ...$change])->assertUnprocessable();
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_recovery_excludes_out_of_scope_wrong_day_unlocked_and_changed_sources(): void
    {
        $owner = $this->member();
        $org = $owner->organizationMemberships()->firstOrFail()->organization_id;
        $department = DB::table('departments')->insertGetId(['organization_id' => $org, 'code' => 'RECOVER', 'name' => 'Recovery department', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $viewer = $this->member('ADMIN', $department);
        $admin = (int) DB::table('roles')->where('code', 'ADMIN')->value('id');
        DB::table('role_permissions')->where('role_id', $admin)
            ->whereIn('permission_id', DB::table('permissions')->select('id')->whereIn('code', ['reports.view', 'ai.insights.view']))
            ->update(['data_scope' => DataScope::DEPARTMENT->value]);
        $changed = $this->report($viewer);
        $unlocked = $this->report($this->member('OFFICE_STAFF', $department));
        config(['daily_report_ai.driver' => 'openai', 'daily_report_ai.gateway.api_key' => 'test-only-key',
            'daily_report_ai.gateway.monthly_budget_usd' => 5, 'work_report_ai.gateway.monthly_budget_usd' => 25,
            'daily_report_ai.gateway.input_usd_per_million_tokens' => .1, 'daily_report_ai.gateway.output_usd_per_million_tokens' => .5]);
        $service = app(DailyDocumentService::class);
        $ids = [];
        foreach ([$changed, $unlocked, $this->report($viewer, '2026-11-01'), $this->report($owner)] as $report) {
            $doc = DailyReportAiDocument::findOrFail($service->request($owner, $report->id)['id']);
            $doc->units()->update(['status' => 'failed', 'attempts' => 1, 'error_code' => 'AI_BUDGET_EXCEEDED']);
            DailyDocumentService::settle($doc);
            $ids[] = $doc->id;
        }
        config(['daily_report_ai.gateway.monthly_budget_usd' => 25]);
        $this->actingAs($viewer)->getJson('/api/ai/daily-documents?date=2026-11-02')
            ->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.reports.0.document.can_recover_budget', true);
        $changed->items()->first()->update(['result' => 'Đã thay đổi']);
        $unlocked->update(['locked_at' => now()->addDay()]);
        Queue::fake();
        $this->postJson('/api/ai/daily-documents/recover-budget', ['date' => '2026-11-02', 'document_ids' => $ids])
            ->assertAccepted()->assertJsonPath('data.queued', 0)->assertJsonPath('data.skipped', 4);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_over_limit_and_synchronous_queue_are_rejected_without_partial_work(): void
    {
        $owner = $this->member();
        $this->report($owner);
        $this->report($this->member('OFFICE_STAFF'));
        config(['daily_report_ai.max_batch_reports' => 1]);
        $this->actingAs($owner)->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertUnprocessable();
        config(['daily_report_ai.max_batch_reports' => 500, 'daily_report_ai.queue_connection' => 'sync']);
        $this->postJson('/api/ai/daily-documents/batch', ['date' => '2026-11-02'])->assertUnprocessable();
        $this->assertDatabaseCount('daily_report_ai_documents', 0);
        Queue::assertNothingPushed();
    }
}
