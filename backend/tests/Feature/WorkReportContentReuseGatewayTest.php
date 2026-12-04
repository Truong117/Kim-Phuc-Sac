<?php

namespace Tests\Feature;

use App\Jobs\GenerateWorkReportAnalysis;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportAnalysisService;
use App\Services\AI\WorkReportAnalysisWorker;
use App\Services\AI\WorkReportEvidence;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WorkReportContentReuseGatewayTest extends TestCase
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

    public function test_exact_employee_and_summary_responses_are_free_across_run_ids_even_after_budget_is_disabled(): void
    {
        $source = $this->pendingRun();
        Http::fake(['api.openai.com/v1/responses' => fn ($request) => Http::response($this->providerResponse($request))]);
        $worker = app(WorkReportAnalysisWorker::class);
        $worker->process($source->units()->where('unit_key', 'like', 'employee:%')->firstOrFail()->id);
        $worker->process($source->units()->where('unit_key', 'summary')->firstOrFail()->id);
        $this->assertSame('completed', $source->refresh()->status);
        $copy = $this->duplicate($source);
        $before = DB::table('ai_budget_periods')->get()->toJson();
        config(['work_report_ai.gateway.monthly_budget_usd' => 0, 'work_report_ai.gateway.api_key' => '']);
        foreach ($copy->units()->get() as $unit) {
            $worker->process($unit->id);
        }
        $this->assertSame('completed', $copy->refresh()->status);
        $this->assertSame($source->result, $copy->result);
        $this->assertSame(0, $copy->reserved_cost_microusd);
        foreach ($copy->units()->get() as $unit) {
            $this->assertSame(0, $unit->cost_microusd);
            $this->assertSame(0, $unit->input_tokens);
            $this->assertSame(0, $unit->output_tokens);
            $this->assertArrayHasKey('_reused_from_usage_record_id', $unit->input);
        }
        $this->assertSame($before, DB::table('ai_budget_periods')->get()->toJson());
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ai_usage_records', 2);
    }

    public function test_simultaneous_worker_waits_without_spending_an_attempt_then_reuses_the_completed_response(): void
    {
        $source = $this->pendingRun();
        $copy = $this->duplicate($source);
        $waiting = $copy->units()->where('unit_key', 'like', 'employee:%')->firstOrFail();
        $worker = app(WorkReportAnalysisWorker::class);
        Http::fake(['api.openai.com/v1/responses' => function ($request) use ($worker, $waiting) {
            $worker->process($waiting->id);
            $this->assertSame('pending', $waiting->refresh()->status);
            $this->assertSame(0, $waiting->attempts);
            $this->assertSame(0, WorkReportAnalysis::findOrFail($waiting->work_report_analysis_id)->reserved_cost_microusd);
            Queue::assertPushed(GenerateWorkReportAnalysis::class, fn ($job) => $job->unitId === $waiting->id && $job->delay !== null);

            return Http::response($this->providerResponse($request));
        }]);
        $worker->process($source->units()->where('unit_key', 'like', 'employee:%')->firstOrFail()->id);
        $worker->process($waiting->id);
        $this->assertSame('completed', $waiting->refresh()->status);
        $this->assertSame(1, $waiting->attempts);
        $this->assertSame(0, $waiting->cost_microusd);
        $this->assertSame($source->units()->where('unit_key', 'like', 'employee:%')->value('ai_usage_record_id'), $waiting->ai_usage_record_id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ai_usage_records', 1);
    }

    public function test_invalid_content_attempts_remain_bounded_across_different_legacy_queued_run_ids(): void
    {
        $source = $this->pendingRun();
        Http::fake(['api.openai.com/v1/responses' => fn ($request) => Http::response($this->providerResponse($request, true))]);
        $worker = app(WorkReportAnalysisWorker::class);
        $copies = [$source, $this->duplicate($source), $this->duplicate($source)];
        foreach ($copies as $index => $copy) {
            $leaf = $copy->units()->where('unit_key', 'like', 'employee:%')->firstOrFail();
            $worker->process($leaf->id);
            $this->assertSame($index < 2 ? 'AI_INVALID_EVIDENCE' : 'AI_CONTENT_ATTEMPTS_EXHAUSTED', $leaf->refresh()->error_code);
            $this->assertSame('failed', $leaf->status);
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ai_usage_records', 1);
        $this->assertSame(2, (int) DB::table('ai_usage_records')->value('reservation_version'));
    }
}
