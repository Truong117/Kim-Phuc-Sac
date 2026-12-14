<?php

namespace Tests\Feature;

use App\Jobs\GenerateWorkReportAnalysis;
use App\Models\AiUsageRecord;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportAnalysisService;
use App\Services\AI\WorkReportAnalysisWorker;
use App\Services\AI\WorkReportEvidence;
use App\Services\AI\WorkReportInterruptedRetry;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WorkReportInterruptedRetryTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private function pendingRun(): WorkReportAnalysis
    {
        $this->seed(AuthorizationSeeder::class);
        $this->travelTo(now()->setDate(2026, 11, 2)->startOfDay());
        $owner = User::factory()->create();
        $membership = $this->createMembership($owner);
        $this->attachRole($membership['membership_id'], (int) DB::table('roles')->where('code', 'OWNER')->value('id'), true);
        $staff = User::factory()->create();
        $this->createMembership($staff);
        $report = DB::table('daily_reports')->insertGetId([
            'organization_id' => $membership['organization_id'], 'user_id' => $staff->id, 'report_date' => '2026-11-01',
            'locked_at' => '2026-11-01 16:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('daily_report_items')->insert(['daily_report_id' => $report, 'content' => 'Chuẩn bị catalogue',
            'result' => 'Đã gửi bản dự thảo', 'status' => 'COMPLETED', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        config(['work_report_ai.enabled' => true, 'work_report_ai.driver' => 'openai',
            'work_report_ai.queue_connection' => 'database',
            'work_report_ai.gateway.api_key' => 'fake-local-only', 'work_report_ai.gateway.monthly_budget_usd' => 50,
            'work_report_ai.gateway.max_attempts' => 3,
            'work_report_ai.gateway.input_usd_per_million_tokens' => 0.2, 'work_report_ai.gateway.output_usd_per_million_tokens' => 0.8]);
        Queue::fake();
        Http::preventStrayRequests();

        return app(WorkReportAnalysisService::class)->request($owner, '2026-11-01', 1, null);
    }

    /** Simulate separate queued rows from before rollout, bypassing the new allocation guard. */
    private function duplicate(WorkReportAnalysis $source): WorkReportAnalysis
    {
        $copy = $source->replicate();
        $copy->forceFill(['cache_key' => hash('sha256', (string) Str::uuid()), 'status' => 'pending',
            'result' => null, 'completed_at' => null, 'reserved_cost_microusd' => 0])->save();
        foreach ($source->units()->get() as $unit) {
            $copy->units()->create(['unit_key' => $unit->unit_key, 'status' => $unit->unit_key === 'summary' ? 'waiting' : 'pending',
                'input' => $unit->unit_key === 'summary' ? [] : $unit->input]);
        }

        return $copy;
    }

    private function providerResponse($request, bool $invalidEvidence = false): array
    {
        $input = json_decode($request['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        $result = WorkReportEvidence::references(WorkReportAnalysisOutput::fake($input), $input);
        if ($invalidEvidence) {
            $result['overview'][0]['evidence'][0]['item_id'] = 9999999;
        }

        return ['status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 100],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]]]]];
    }

    private function interrupted(): array
    {
        $run = $this->pendingRun();
        Http::fake(['api.openai.com/v1/responses' => fn ($request) => Http::response($this->providerResponse($request))]);
        $worker = app(WorkReportAnalysisWorker::class);
        $unit = $run->units()->where('unit_key', 'like', 'employee:%')->firstOrFail();
        $worker->process($unit->id);
        $worker->process($run->units()->where('unit_key', 'summary')->firstOrFail()->id);
        $unit->refresh();
        $usage = AiUsageRecord::findOrFail($unit->ai_usage_record_id);
        $usage->update(['status' => 'failed', 'error_code' => 'AI_STALE_REQUEST', 'response_payload' => null,
            'input_tokens' => null, 'output_tokens' => null, 'estimated_cost_microusd' => 580000]);
        $unit->update(['status' => 'failed', 'result' => null, 'error_code' => 'AI_OUTCOME_UNKNOWN',
            'ai_usage_record_id' => null, 'input_tokens' => null, 'output_tokens' => null, 'cost_microusd' => null]);
        $run->update(['status' => 'partial']);
        Queue::fake();
        Http::fake(['api.openai.com/v1/responses' => fn ($request) => Http::response($this->providerResponse($request))]);

        return [$run->refresh(), $unit->refresh(), $usage->refresh(), $run->requester];
    }

    public function test_explicit_retry_restores_only_employee_once_and_preserves_summary_and_original_possible_charge(): void
    {
        [$run, $unit, $usage, $owner] = $this->interrupted();
        $summary = $run->units()->where('unit_key', 'summary')->firstOrFail();
        $oldResult = $summary->result;
        $oldUsage = $usage->getAttributes();
        $oldReservation = $run->reserved_cost_microusd;
        $key = (string) Str::uuid();
        $payload = ['unit_id' => $unit->id, 'idempotency_key' => $key, 'acknowledge_cost' => true];
        $this->actingAs($owner, 'web')->postJson('/api/ai/work-report-analyses/'.$run->id.'/retry-interrupted', $payload)
            ->assertAccepted()->assertJsonPath('data.status', 'pending');
        app(WorkReportInterruptedRetry::class)->retry($owner, $run->id, $unit->id, $key);
        Queue::assertPushed(GenerateWorkReportAnalysis::class, 1);
        app(WorkReportAnalysisWorker::class)->process($unit->id);
        app(WorkReportAnalysisWorker::class)->process($unit->id);
        $this->assertSame('completed', $unit->refresh()->status);
        $this->assertSame(2, $unit->attempts);
        $this->assertNotNull($unit->result);
        $this->assertNull($unit->cost_microusd); // Prior outcome is still unknown.
        $this->assertSame($oldUsage, $usage->refresh()->getAttributes());
        $this->assertGreaterThan($oldReservation, $run->refresh()->reserved_cost_microusd);
        $this->assertSame($oldResult, $summary->refresh()->result);
        $this->assertSame(1, $summary->attempts);
        $this->assertSame('partial', $run->status);
        $dto = app(WorkReportAnalysisService::class)->payload($owner, $run);
        $this->assertTrue($dto['summary_needs_refresh']);
        $this->assertSame([], $dto['interrupted_units']);
        $this->assertFalse($dto['can_retry']);
        $this->assertTrue($dto['can_regenerate_summary']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ai_usage_records', 3);
        $this->assertSame($oldResult, $run->result);
        $this->postJson('/api/ai/work-report-analyses/'.$run->id.'/retry-interrupted', $payload)->assertAccepted();
        Queue::assertPushed(GenerateWorkReportAnalysis::class, 1);
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/ai/work-report-analyses/'.$run->id.'/retry-interrupted', $payload)->assertUnprocessable();
    }

    public function test_acknowledgement_and_manager_permission_are_required(): void
    {
        [$run, $unit, , $owner] = $this->interrupted();
        $payload = ['unit_id' => $unit->id, 'idempotency_key' => (string) Str::uuid()];
        $url = '/api/ai/work-report-analyses/'.$run->id.'/retry-interrupted';
        $this->actingAs($owner, 'web')->postJson($url, $payload)->assertUnprocessable();
        $staff = User::factory()->create();
        $membership = $this->createMembership($staff);
        $this->attachRole($membership['membership_id'], (int) DB::table('roles')->where('code', 'SALES_STAFF')->value('id'), true);
        $this->app['auth']->forgetGuards();
        $this->actingAs($staff, 'web')->postJson($url, [...$payload, 'acknowledge_cost' => true])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_attempt_cap_active_work_and_other_units_cannot_be_bypassed(): void
    {
        [$run, $unit, , $owner] = $this->interrupted();
        $url = '/api/ai/work-report-analyses/'.$run->id.'/retry-interrupted';
        $payload = ['unit_id' => $unit->id, 'idempotency_key' => (string) Str::uuid(), 'acknowledge_cost' => true];
        $unit->update(['attempts' => 2]);
        $this->actingAs($owner, 'web')->postJson($url, $payload)->assertUnprocessable();
        $unit->update(['attempts' => 1]);
        config(['work_report_ai.unit_attempts' => 1]);
        $this->postJson($url, $payload)->assertUnprocessable();
        config(['work_report_ai.unit_attempts' => 2]);
        $run->update(['status' => 'running']);
        $this->postJson($url, $payload)->assertUnprocessable();
        $run->update(['status' => 'partial']);
        $payload['unit_id'] = $run->units()->where('unit_key', 'summary')->value('id');
        $this->postJson($url, $payload)->assertUnprocessable();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_failed_recovery_sends_only_one_http_request_and_cannot_be_automatically_retried(): void
    {
        [$run, $unit, , $owner] = $this->interrupted();
        app(WorkReportInterruptedRetry::class)->retry($owner, $run->id, $unit->id, (string) Str::uuid());
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['error' => ['message' => 'temporary']], 503)]);
        app(WorkReportAnalysisWorker::class)->process($unit->id);
        $this->assertSame('failed', $unit->refresh()->status);
        $this->assertSame(2, $unit->attempts);
        $this->assertFalse(WorkReportInterruptedRetry::eligible($run->refresh(), $unit));
        app(WorkReportAnalysisService::class)->retry($owner, $run->id);
        app(WorkReportAnalysisWorker::class)->process($unit->id);
        Http::assertSentCount(1);
        $this->assertSame(2, $unit->refresh()->attempts);
    }

    public function test_current_budget_still_blocks_new_calls_without_refunding_original_cost(): void
    {
        [$run, $unit, $usage, $owner] = $this->interrupted();
        $oldReservation = $run->reserved_cost_microusd;
        app(WorkReportInterruptedRetry::class)->retry($owner, $run->id, $unit->id, (string) Str::uuid());
        config(['work_report_ai.gateway.monthly_budget_usd' => 0.000001]);
        app(WorkReportAnalysisWorker::class)->process($unit->id);
        $this->assertSame('AI_BUDGET_EXCEEDED', $unit->refresh()->error_code);
        $this->assertSame($oldReservation, $run->refresh()->reserved_cost_microusd);
        $this->assertSame(580000, $usage->refresh()->estimated_cost_microusd);
        Http::assertNothingSent();
    }

    public function test_duplicate_historical_rows_share_the_single_approved_recovery_cache(): void
    {
        [$run, $unit, , $owner] = $this->interrupted();
        $copy = $this->duplicate($run);
        $copy->update(['status' => 'partial', 'result' => $run->result]);
        $other = $copy->units()->where('unit_key', 'like', 'employee:%')->firstOrFail();
        $other->update(['status' => 'failed', 'attempts' => 1, 'error_code' => 'AI_OUTCOME_UNKNOWN']);
        $copy->units()->where('unit_key', 'summary')->firstOrFail()->update(['status' => 'completed', 'result' => $run->result]);
        foreach ([[$run, $unit], [$copy, $other]] as [$analysis, $leaf]) {
            app(WorkReportInterruptedRetry::class)->retry($owner, $analysis->id, $leaf->id, (string) Str::uuid());
            app(WorkReportAnalysisWorker::class)->process($leaf->id);
            $this->assertSame('completed', $leaf->refresh()->status);
        }
        Http::assertSentCount(1);
        $this->assertSame($unit->refresh()->ai_usage_record_id, $other->refresh()->ai_usage_record_id);
        $this->assertSame(0, $copy->refresh()->reserved_cost_microusd);
    }
}
