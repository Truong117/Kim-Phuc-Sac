<?php

namespace Tests\Feature;

use App\Models\AiBudgetPeriod;
use App\Models\AiUsageRecord;
use App\Models\User;
use App\Services\AI\AiCostLedger;
use App\Services\AI\AiCostSummary;
use App\Services\AI\AiGatewayException;
use App\Services\Assistant\AssistantAi;
use App\Services\Assistant\AssistantAiBudget;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\OrganizationStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

final class AssistantAiTest extends TestCase
{
    use AuthorizationFixtures;
    use RefreshDatabase;

    private User $user;

    private AssistantAi $ai;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-31T16:59:58Z'));
        config(['assistant.v2.enabled' => true, 'kps_ai.api_key' => 'fake-key', 'assistant_ai.monthly_usd' => 2,
            'assistant_ai.total_monthly_usd' => null]);
        $this->user = $this->viewer();
        $this->ai = app(AssistantAi::class);
    }

    private function viewer(): User
    {
        $user = User::factory()->create();
        $this->createMembership($user);

        return $user;
    }

    private function response(string $text = '{"topic":"today"}', bool $withUsage = true): array
    {
        return [
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]],
            'usage' => $withUsage ? ['input_tokens' => 1500, 'output_tokens' => 100] : [],
        ];
    }

    private function ask(string $id, string $kind = 'intent', ?User $user = null, string $text = 'test input'): array
    {
        return $this->ai->run($user ?? $this->user, $kind, $id, 'Test', ['signals' => [$text]], [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['topic'],
            'properties' => ['topic' => ['type' => 'string', 'enum' => ['today', 'overdue']]],
        ]);
    }

    private function blocked(string $id, string $kind, string $code): void
    {
        try {
            $this->ask($id, $kind);
            $this->fail('Expected the assistant call to be blocked.');
        } catch (AiGatewayException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_luna_and_terra_use_one_turn_two_charges_and_no_stored_content(): void
    {
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->response())]);
        $this->assertTrue($this->ai->status($this->user)['available']);
        $this->assertSame(['topic' => 'today'], $this->ask('request-a'));
        $this->assertSame(['topic' => 'today'], $this->ask('request-a', 'draft'));
        $this->blocked('request-a', 'draft', 'AI_DUPLICATE_REQUEST');
        $this->blocked('request-a', 'intent', 'AI_DUPLICATE_REQUEST');
        Http::assertSentCount(2);
        foreach (['gpt-6-luna', 'gpt-6.1-terra'] as $model) {
            Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/responses'
                && $r['model'] === $model && $r['store'] === false && $r['text']['format']['strict']
                && $r['reasoning']['effort'] === 'none' && ! isset($r['tools']));
        }
        $this->assertDatabaseCount('ai_usage_records', 2);
        $this->assertDatabaseCount('ai_cost_charge_entries', 2);
        $this->assertDatabaseMissing('ai_budget_periods', ['provider' => 'openai']);
        foreach (AiUsageRecord::all() as $row) {
            $this->assertNull($row->getRawOriginal('response_payload'));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row->request_fingerprint);
        }
        $state = $this->ai->status($this->user);
        $this->assertSame(9, $state['remaining']);
        $this->assertSame(2, $state['drafts_remaining']);
        $this->assertArrayNotHasKey('spent', $state);
        $summary = $this->ai->budget($this->user);
        $this->assertSame(0.0022, $summary['spent']);
        $this->assertSame(2, $summary['calls']);
        $this->assertEquals(0, $summary['reserved']);
        $this->assertSame('2026-12', $summary['period']);
        $today = CarbonImmutable::now('Asia/Ho_Chi_Minh');
        $usage = app(AiCostSummary::class)->read(AiUsageRecord::first()->organization_id, $today, $today, []);
        $this->assertSame(2200, $usage['summary']['estimated_cost_microusd']);
        $this->ask('request-a', 'intent', $this->viewer());
        Http::assertSentCount(3);
    }

    public function test_http_intent_to_gateway_only_sends_closed_labels_and_returns_scoped_filter(): void
    {
        $this->seed([AuthorizationSeeder::class, OrganizationStructureSeeder::class]);
        $user = $this->user;
        $membership = DB::table('organization_memberships')->where('user_id', $user->id)->value('id');
        $this->attachRole($membership, $this->createRole('SALES_STAFF'), true);
        $this->actingAs($user, 'web');
        config(['crm.enabled' => true, 'assistant.v2.users' => (string) $user->id,
            'assistant.v2.intent' => (string) $user->id]);
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->response(
            '{"topic":"care","period":"upcoming","draft":"none"}'
        ))]);
        $this->getJson('/api/assistant')->assertOk()->assertJsonPath('ai.enabled', true)->assertJsonMissingPath('ai.budget');
        $this->postJson('/api/assistant/intent', ['requestId' => (string) Str::uuid(), 'consent' => true,
            'question' => 'Lịch sắp tới Nguyễn Văn An', 'previous' => ['topic' => 'care', 'window' => 'today']])
            ->assertOk()->assertExactJson(['assisted' => true, 'query' => ['topic' => 'care', 'window' => 'upcoming']]);
        Http::assertSent(fn (Request $r) => $r['model'] === 'gpt-6-luna'
            && json_decode($r['input'][0]['content'][0]['text'], true) ===
                ['signals' => ['care', 'upcoming'], 'previous' => ['topic' => 'care', 'window' => 'today']]);
        $this->getJson('/api/assistant')->assertOk()->assertJsonPath('ai.remaining', 9);
        Http::assertSentCount(1);
    }

    public function test_limits_per_person_allow_tenth_turn_to_finish_and_reset_at_local_midnight(): void
    {
        Http::fake(['*' => Http::response($this->response())]);
        $this->ask('draft-a', 'draft');
        $this->ask('draft-b', 'draft');
        foreach (range(3, 10) as $i) {
            $this->ask('turn-'.$i);
        }
        $this->blocked('turn-11', 'intent', 'AI_DAILY_LIMIT');
        $this->ask('turn-10', 'draft');
        $this->blocked('turn-9', 'draft', 'AI_DRAFT_LIMIT');
        $this->assertSame('limit', $this->ai->status($this->user)['reason']);
        $other = $this->viewer();
        $this->assertSame(10, $this->ai->status($other)['remaining']);
        $this->travel(4)->seconds();
        $this->assertSame(10, $this->ai->status($this->user)['remaining']);
        $this->assertSame(3, $this->ai->status($this->user)['drafts_remaining']);
        $this->ask('next-day');
        $this->travel(7)->hours();
        $this->assertSame(9, $this->ai->status($this->user)['remaining']);
        $this->assertSame('2027-01', $this->ai->budget($this->user)['period']);
        $this->assertSame(0, $this->ai->budget($this->user)['calls']);
        $this->ask('january');
        $this->assertDatabaseCount('ai_budget_periods', 2);
        Http::assertSentCount(13);
    }

    public function test_budget_is_reserved_in_advance_pauses_drafts_and_cannot_spend_reports(): void
    {
        $reports = AiBudgetPeriod::query()->create(['environment' => 'testing', 'provider' => 'openai',
            'billing_period' => '2026-12', 'reserved_cost_microusd' => 5300000, 'spent_cost_microusd' => 1200000]);
        $chat = AiBudgetPeriod::query()->create(app(AssistantAiBudget::class)->period() + [
            'spent_cost_microusd' => 1750000, 'reserved_cost_microusd' => 50000,
        ]);
        $this->assertFalse($this->ai->status($this->user)['drafts_available']);
        $this->blocked('draft', 'draft', 'AI_BUDGET_EXCEEDED');
        $chat->update(['spent_cost_microusd' => 1999000, 'reserved_cost_microusd' => 0]);
        Http::fake(function () use ($chat) {
            $this->assertSame(800, $chat->fresh()->reserved_cost_microusd);
            $this->assertSame('budget', $this->ai->status($this->user)['reason']);
            $this->blocked('concurrent', 'intent', 'AI_BUDGET_EXCEEDED');

            return Http::response($this->response());
        });
        $this->ask('last');
        $this->assertSame(1999200, $chat->fresh()->spent_cost_microusd);
        $this->assertSame(0, $chat->fresh()->reserved_cost_microusd);
        $this->assertSame(5300000, $reports->fresh()->reserved_cost_microusd);
        $this->assertSame(1200000, $reports->fresh()->spent_cost_microusd);
        config(['assistant_ai.monthly_usd' => 100, 'assistant_ai.total_monthly_usd' => 11,
            'kps_ai.monthly_budget_usd' => 10]);
        $this->assertEquals(1, $this->ai->budget($this->user)['limit']);
        $this->blocked('after-cap-lowered', 'intent', 'AI_BUDGET_EXCEEDED');
        Http::assertSentCount(1);
    }

    public function test_ambiguous_costs_stay_reserved_and_settle_once_in_the_original_period(): void
    {
        Http::fake(['*' => Http::sequence()->push($this->response(withUsage: false))->push([], 503)]);
        $this->ask('unknown');
        $this->blocked('failure', 'intent', 'AI_PROVIDER_UNAVAILABLE');
        $this->blocked('failure', 'intent', 'AI_DUPLICATE_REQUEST');
        Http::assertSentCount(2);
        $this->assertSame(0.0016, $this->ai->budget($this->user)['reserved']);
        $this->assertEquals(0, $this->ai->budget($this->user)['spent']);
        $row = AiUsageRecord::query()->where('error_code', 'AI_USAGE_PENDING')->firstOrFail();
        $this->assertSame(1600, AiCostLedger::reservations($row->organization_id));
        $this->travel(1)->day();
        $this->assertEquals(0, $this->ai->budget($this->user)['reserved']);
        $ledger = app(AssistantAiBudget::class);
        foreach (range(1, 2) as $i) {
            $this->assertSame(200, $ledger->settle($row, 1500, 100, 200, null));
        }
        $this->assertDatabaseHas('ai_budget_periods', ['billing_period' => '2026-12',
            'reserved_cost_microusd' => 800, 'spent_cost_microusd' => 200]);
        $this->assertDatabaseCount('ai_cost_charge_entries', 1);
    }

    public function test_invalid_output_refuses_unknown_keys_enum_values_and_extra_fields(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->response('{"topic":"today","url":"url"}'))
            ->push($this->response('{"topic":"other"}'))
            ->push($this->response('{}'))]);
        foreach (range(1, 3) as $i) {
            $this->blocked('invalid-'.$i, 'intent', 'AI_INVALID_SCHEMA');
        }
        $this->assertSame(3, $this->ai->budget($this->user)['errors']);
        $this->assertDatabaseMissing('ai_usage_records', ['status' => 'completed']);
        Http::assertSentCount(3);
    }

    public function test_budget_threshold_handles_pending_and_does_not_notify_on_read(): void
    {
        Log::spy();
        AiBudgetPeriod::query()->create(app(AssistantAiBudget::class)->period() + [
            'spent_cost_microusd' => 1349900, 'reserved_cost_microusd' => 50000,
        ]);
        Http::fake(['*' => Http::response($this->response())]);
        $this->ask('warning');
        $this->ai->budget($this->user);
        $this->ai->budget($this->user);
        Log::shouldHaveReceived('warning')->with('assistant.budget.threshold',
            ['period' => '2026-12', 'level' => 'warning'])->once();
    }

    public function test_unsupported_model_missing_credentials_and_production_are_unavailable(): void
    {
        Http::fake();
        $this->blocked('invalid', 'gpt-6.2-sol', 'AI_NOT_CONFIGURED');
        config(['kps_ai.api_key' => '']);
        $this->assertSame('unavailable', $this->ai->status($this->user)['reason']);
        $this->blocked('disabled', 'intent', 'AI_NOT_CONFIGURED');
        config(['kps_ai.api_key' => 'fake-key', 'assistant.v2.enabled' => false]);
        $this->assertFalse($this->ai->status($this->user)['available']);
        $this->blocked('chat-off', 'draft', 'AI_NOT_CONFIGURED');
        config(['assistant.v2.enabled' => true]);
        app()->detectEnvironment(fn () => 'production');
        $this->assertFalse($this->ai->status($this->user)['available']);
        $this->blocked('production', 'draft', 'AI_NOT_CONFIGURED');
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_usage_records', 0);
    }
}
