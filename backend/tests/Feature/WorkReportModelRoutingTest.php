<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use App\Services\AI\WorkReportAnalysisOutput;
use App\Services\AI\WorkReportDecision;
use App\Services\AI\WorkReportEvidence;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WorkReportModelRoutingTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private const ENDPOINT = '/api/ai/work-report-analyses';

    private const TERRA = 'gpt-6.1-terra';

    private const SOL = 'gpt-6.2-sol';

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(AuthorizationSeeder::class);
        $owner = User::factory()->create();
        $member = $this->createMembership($owner);
        $this->attachRole($member['membership_id'], (int) DB::table('roles')->where('code', 'OWNER')->value('id'), true);
        $this->actingAs($owner, 'web');
        $this->date = now('Asia/Ho_Chi_Minh')->subDay()->toDateString();
        $this->addReport();
        config([
            'work_report_ai.enabled' => true, 'work_report_ai.driver' => 'openai',
            'work_report_ai.routing_enabled' => true, 'work_report_ai.use_daily_documents' => false,
            'work_report_ai.gateway.api_key' => 'test-only-routing-key', 'work_report_ai.gateway.monthly_budget_usd' => 50,
            'work_report_ai.max_run_budget_usd' => 5,
            // Deliberately different legacy rates to detect calls priced with the fallback settings.
            'work_report_ai.gateway.model' => 'gpt-6.1-sol',
            'work_report_ai.gateway.input_usd_per_million_tokens' => 0.2,
            'work_report_ai.gateway.output_usd_per_million_tokens' => 0.8,
        ]);
    }

    private function addReport(): void
    {
        $employee = User::factory()->create();
        $member = $this->createMembership($employee);
        $report = DailyReport::create(['organization_id' => $member['organization_id'], 'user_id' => $employee->id,
            'report_date' => $this->date, 'locked_at' => now()->subHour()]);
        $report->items()->create(['content' => 'Chờ duyệt nội dung', 'result' => 'Chưa phát hành', 'status' => 'BLOCKED', 'sort_order' => 1]);
    }

    private function fakeProvider(bool $invalidFirstDecision = false): void
    {
        Http::fake(['api.openai.com/v1/responses' => function (Request $request) use (&$invalidFirstDecision) {
            $input = json_decode($request['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            if ($input['analysis_stage'] === 'management') {
                $claim = $input['parts'][0]['attention'][0];
                $claim['text'] = 'Sol đề xuất duyệt nội dung';
                if ($invalidFirstDecision) {
                    // The original report has a result, but Terra only cited content.
                    $claim['evidence'][0]['field'] = 'result';
                    $invalidFirstDecision = false;
                }
                $result = ['recommendations' => [WorkReportDecision::fake($claim, true)]];
            } else {
                $result = WorkReportAnalysisOutput::fake($input);
                if ($request['model'] === self::TERRA) {
                    $result['recommendations'] = [];
                }
            }
            $wire = WorkReportEvidence::references($result, $input);

            return Http::response(['status' => 'completed', 'usage' => ['input_tokens' => 120, 'output_tokens' => 20],
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($wire, JSON_THROW_ON_ERROR)]]]],
            ]);
        }]);
    }

    private function sentModels(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]['model'])->all();
    }

    public function test_terra_handles_all_daily_batches_and_sol_only_writes_management_recommendations(): void
    {
        $this->addReport();
        config(['work_report_ai.summary_parts_per_batch' => 1]);
        $this->fakeProvider();
        $period = ['end_date' => $this->date, 'days' => 1];
        $id = $this->postJson(self::ENDPOINT, $period)->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.config_changed', false)
            ->assertJsonPath('data.model', self::TERRA)->assertJsonPath('data.management_model', self::SOL)
            ->assertJsonPath('data.summary_parts', 2)->assertJsonCount(2, 'data.result.attention')
            ->assertJsonPath('data.result.recommendations.0.text', 'Sol đề xuất duyệt nội dung')
            ->assertJsonPath('data.result.recommendations.0.evidence.0.quote', 'Chờ duyệt nội dung')
            ->assertJsonPath('data.usage.cost_microusd', 5 * 220 + 440)->json('data.id');
        $this->assertSame([...array_fill(0, 5, self::TERRA), self::SOL], $this->sentModels());
        Http::assertNotSent(fn (Request $request) => ! $request->hasHeader('Authorization', 'Bearer test-only-routing-key'));
        foreach (Http::recorded()->take(5) as [$request]) {
            $this->assertSame(0, $request['text']['format']['schema']['properties']['recommendations']['maxItems']);
        }
        $management = Http::recorded()->last()[0];
        $this->assertTrue($management['text']['format']['strict']);
        $this->assertSame(['recommendations'], array_keys($management['text']['format']['schema']['properties']));
        $this->assertStringNotContainsString('work_inventory', $management['input'][0]['content'][0]['text']);
        $this->assertDatabaseHas('ai_usage_records', ['model' => self::TERRA, 'estimated_cost_microusd' => 220]);
        $this->assertDatabaseHas('ai_usage_records', ['model' => self::SOL, 'estimated_cost_microusd' => 440]);
        $this->assertDatabaseHas('ai_budget_periods', ['spent_cost_microusd' => 1540, 'reserved_cost_microusd' => 0]);
        $this->assertStringNotContainsString('test-only-routing-key', json_encode(WorkReportAnalysis::findOrFail($id)->analysis_config, JSON_THROW_ON_ERROR));
        $this->postJson(self::ENDPOINT, $period)->assertAccepted()->assertJsonPath('data.id', $id);
        Http::assertSentCount(6);
    }

    public function test_management_unit_counts_toward_the_limit_before_the_first_call(): void
    {
        config(['work_report_ai.max_units' => 2]);
        $this->fakeProvider();
        $this->postJson(self::ENDPOINT, ['end_date' => $this->date, 'days' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('scope');
        Http::assertNothingSent();
        $this->assertDatabaseCount('work_report_analyses', 0);
    }

    public function test_regeneration_uses_the_original_period_and_only_reuses_compatible_employee_work(): void
    {
        $this->fakeProvider();
        foreach ([1, 7] as $days) {
            $id = $this->postJson(self::ENDPOINT, ['end_date' => $this->date, 'days' => $days])
                ->assertAccepted()->assertJsonPath('data.status', 'completed')->json('data.id');
            $this->postJson(self::ENDPOINT.'/'.$id.'/regenerate', ['idempotency_key' => (string) Str::uuid(),
                'review_feedback' => 'Nêu rõ vướng mắc.', 'summary_only' => true])
                ->assertAccepted()->assertJsonPath('data.status', 'completed')
                ->assertJsonPath('data.model', $days === 1 ? self::TERRA : self::SOL)
                ->assertJsonPath('data.reused_employee_units', 1)
                ->assertJsonPath('data.management_model', self::SOL);
        }
        $this->assertSame([self::TERRA, self::TERRA, self::SOL, self::TERRA, self::SOL,
            self::SOL, self::SOL, self::SOL], $this->sentModels());
    }

    public function test_management_reserves_at_sol_rates_before_sending_the_request(): void
    {
        // $0.10 per Terra reservation and $0.20 for Sol. The remaining $0.15 must block Sol.
        config([
            'work_report_ai.gateway.max_input_tokens' => 50000, 'work_report_ai.gateway.max_attempts' => 1,
            'work_report_ai.employee_output_tokens' => 10000, 'work_report_ai.summary_output_tokens' => 10000,
            'work_report_ai.max_run_budget_usd' => 0.35,
        ]);
        $this->fakeProvider();
        $this->postJson(self::ENDPOINT, ['end_date' => $this->date, 'days' => 1])->assertAccepted()
            ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.errors.0.unit_key', 'summary:management')
            ->assertJsonPath('data.errors.0.code', 'AI_RUN_BUDGET_EXCEEDED');
        $this->assertSame([self::TERRA, self::TERRA], $this->sentModels());
    }

    public static function dailyRoutes(): array
    {
        return [['daily'], ['management']];
    }

    #[DataProvider('dailyRoutes')]
    public function test_unpriced_model_rejects_the_daily_request_before_paying_for_terra(string $route): void
    {
        config(['work_report_ai.routes.'.$route => 'unknown-model']);
        $this->fakeProvider();
        $this->postJson(self::ENDPOINT, ['end_date' => $this->date, 'days' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('model');
        Http::assertNothingSent();
        $this->assertDatabaseCount('work_report_analyses', 0);
        $this->assertDatabaseCount('ai_usage_records', 0);
    }

    public function test_retry_after_an_unseen_citation_reuses_terra_and_keeps_the_saved_sol_route(): void
    {
        $this->fakeProvider(invalidFirstDecision: true);
        $id = $this->postJson(self::ENDPOINT, ['end_date' => $this->date, 'days' => 1])->assertAccepted()
            ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.can_retry', true)
            ->assertJsonPath('data.errors.0.unit_key', 'summary:management')
            ->assertJsonPath('data.errors.0.code', 'AI_INVALID_EVIDENCE')->json('data.id');
        config(['work_report_ai.routing_enabled' => false]);
        $this->postJson(self::ENDPOINT.'/'.$id.'/retry')->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.config_changed', true)
            ->assertJsonPath('data.result.recommendations.0.text', 'Sol đề xuất duyệt nội dung');
        $this->assertSame([self::TERRA, self::TERRA, self::SOL, self::SOL], $this->sentModels());
        $this->assertDatabaseHas('ai_budget_periods', ['spent_cost_microusd' => 1320]);
    }

    public static function multiDayPeriods(): array
    {
        return ['week' => [7], 'month' => [30], 'explicit range' => [31]];
    }

    #[DataProvider('multiDayPeriods')]
    public function test_multi_day_reports_use_sol_throughout_without_duplicate_recommendations(int $days): void
    {
        $this->fakeProvider();
        $filters = $days === 31 ? ['start_date' => now('Asia/Ho_Chi_Minh')->subDays(31)->toDateString()] : ['days' => $days];
        $this->postJson(self::ENDPOINT, ['end_date' => $this->date, ...$filters])->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.model', self::SOL)
            ->assertJsonPath('data.config_changed', false)->assertJsonCount(1, 'data.result.recommendations')
            ->assertJsonPath('data.usage.cost_microusd', 880);
        $this->assertSame([self::SOL, self::SOL], $this->sentModels());
    }

    public function test_routing_can_be_enabled_without_reusing_the_legacy_daily_result(): void
    {
        config(['work_report_ai.routing_enabled' => false]);
        $this->fakeProvider();
        $period = ['end_date' => $this->date, 'days' => 1];
        $id = $this->postJson(self::ENDPOINT, $period)->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.usage.cost_microusd', 80)->json('data.id');
        config(['work_report_ai.routing_enabled' => true]);
        $new = $this->postJson(self::ENDPOINT, $period)->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.reused_employee_units', 0)->json('data.id');
        $this->assertNotSame($id, $new);
        $this->assertSame(['gpt-6.1-sol', 'gpt-6.1-sol', self::TERRA, self::TERRA, self::SOL], $this->sentModels());
    }
}
