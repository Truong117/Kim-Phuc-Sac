<?php

namespace Tests\Feature;

use App\Models\AiBudgetPeriod;
use App\Models\User;
use App\Services\AI\OpenAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class AiCostMonitoringTest extends TestCase
{
    use AuthorizationFixtures;
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-03T03:00:00Z'));
        Http::fake();
        Queue::fake();
        $this->mock(OpenAiGateway::class)->shouldNotReceive('respond');
    }

    public function test_costs_require_authentication(): void
    {
        $this->getJson('/api/ai/costs')->assertUnauthorized();
    }

    public static function allowedRoles(): array
    {
        return [['OWNER'], ['ADMIN'], ['EXECUTIVE_ASSISTANT']];
    }

    #[DataProvider('allowedRoles')]
    public function test_managers_can_read_and_see_navigation(string $role): void
    {
        [$user] = $this->actor($role);
        $this->actingAs($user)->getJson('/api/ai/costs')->assertOk()->assertJsonPath('data.summary.records', 0);
        $this->getJson('/api/navigation')->assertOk()->assertJsonFragment(['ai.costs']);
    }

    public static function deniedContexts(): array
    {
        return [
            ['HR_MANAGER', 'ORGANIZATION', true, true, true],
            ['OFFICE_STAFF', 'ORGANIZATION', true, true, true],
            ['DEPARTMENT_MANAGER', 'ORGANIZATION', true, true, true],
            ['ADMIN', 'DEPARTMENT', true, true, true],
            ['ADMIN', 'SELF', true, true, true],
            ['ADMIN', 'ORGANIZATION', false, true, true],
            ['ADMIN', 'ORGANIZATION', true, false, true],
            ['ADMIN', 'ORGANIZATION', true, true, false],
        ];
    }

    #[DataProvider('deniedContexts')]
    public function test_permissions_and_membership_guard_api_and_navigation(string $role, string $scope, bool $aiPermission, bool $membershipActive, bool $organizationActive): void
    {
        [$user] = $this->actor($role, $scope, $aiPermission, $membershipActive, $organizationActive);
        $this->actingAs($user)->getJson('/api/ai/costs')->assertStatus($membershipActive && $organizationActive ? 403 : 401);
        $navigation = $this->getJson('/api/navigation');
        if ($navigation->status() === 200) {
            $this->assertNotContains('ai.costs', $navigation->json('items'));
        } else {
            $navigation->assertStatus($membershipActive && $organizationActive ? 403 : 401);
        }
    }

    public function test_organization_scope_is_required_even_if_reports_permission_is_missing(): void
    {
        [$user, , $role] = $this->actor();
        DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $this->createPermission('reports.view'))->delete();
        $this->actingAs($user)->getJson('/api/ai/costs')->assertForbidden();
        $this->assertNotContains('ai.costs', $this->getJson('/api/navigation')->json('items'));
    }

    public function test_metadata_is_scoped_summed_and_repeated_reads_do_not_call_or_write(): void
    {
        [$user, $org] = $this->actor('ADMIN', 'ALL');
        $this->record($user, $org, ['input_tokens' => 100, 'output_tokens' => 30, 'estimated_cost_microusd' => 123456]);
        $this->record($user, $org, ['status' => 'failed', 'input_tokens' => null, 'output_tokens' => null, 'attempts' => 3, 'reservation_version' => 2, 'estimated_cost_microusd' => 200000, 'error_code' => 'AI_TIMEOUT']);
        $this->record($user, $org, ['status' => 'rejected', 'input_tokens' => 0, 'output_tokens' => 0, 'estimated_cost_microusd' => 0]);
        $this->record($user, $org, ['status' => 'running', 'input_tokens' => null, 'output_tokens' => null, 'attempts' => 0, 'reserved_cost_microusd' => 500000]);
        $other = $this->createMembership(User::factory()->create(), organizationCode: 'OTHER');
        $this->record($user, $other['organization_id'], ['model' => 'private-other-model', 'estimated_cost_microusd' => 900000]);
        $this->record($user, $org, ['model' => 'private-staging-model'], 'staging');
        $this->record($user, $org, ['started_at' => '2026-11-30 16:59:59']);
        $beforeRecords = DB::table('ai_usage_records')->get()->toJson();
        $beforePeriods = DB::table('ai_budget_periods')->get()->toJson();
        DB::enableQueryLog();

        for ($i = 0; $i < 2; $i++) {
            $response = $this->actingAs($user)->getJson('/api/ai/costs');
            $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.period.start_date', '2026-12-01')
                ->assertJsonPath('data.period.end_date', '2026-12-03')
                ->assertJsonPath('data.summary.records', 4)
                ->assertJsonPath('data.summary.attempts', 5)
                ->assertJsonPath('data.summary.input_tokens', 100)
                ->assertJsonPath('data.summary.output_tokens', 30)
                ->assertJsonPath('data.summary.estimated_cost_microusd', 323456)
                ->assertJsonPath('data.summary.reserved_cost_microusd', 500000)
                ->assertJsonPath('data.summary.failed', 1)
                ->assertJsonPath('data.summary.rejected', 1)
                ->assertJsonPath('data.summary.running', 1)
                ->assertJsonPath('data.summary.missing_usage', 1)
                ->assertJsonPath('data.summary.retried_records', 1)
                ->assertJsonCount(3, 'data.daily');
            foreach (['private-other-model', 'private-staging-model', 'response_payload', 'request_fingerprint', 'requested_by_user_id', 'billing_period', 'spent_cost_microusd', 'private-content'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }
        foreach (DB::getQueryLog() as $query) {
            if (str_contains($query['query'], 'ai_usage_records')) {
                $this->assertStringNotContainsString('response_payload', $query['query']);
                $this->assertStringNotContainsString('request_fingerprint', $query['query']);
            }
        }
        DB::disableQueryLog();
        $this->assertSame($beforeRecords, DB::table('ai_usage_records')->get()->toJson());
        $this->assertSame($beforePeriods, DB::table('ai_budget_periods')->get()->toJson());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_vietnam_days_include_exact_utc_boundaries_across_months(): void
    {
        [$user, $org] = $this->actor();
        foreach (['2026-11-29 16:59:59', '2026-11-29 17:00:00', '2026-11-30 16:59:59', '2026-11-30 17:00:00', '2026-12-01 16:59:59', '2026-12-01 17:00:00'] as $time) {
            $this->record($user, $org, ['started_at' => $time, 'estimated_cost_microusd' => 101]);
        }
        $this->actingAs($user)->getJson('/api/ai/costs?start_date=2026-11-30&end_date=2026-12-01')->assertOk()
            ->assertJsonPath('data.summary.records', 4)->assertJsonPath('data.summary.estimated_cost_microusd', 404)
            ->assertJsonPath('data.daily.0.key', '2026-11-30')->assertJsonPath('data.daily.0.records', 2)
            ->assertJsonPath('data.daily.1.key', '2026-12-01')->assertJsonPath('data.daily.1.records', 2);
    }

    public function test_filters_apply_to_every_group_and_pagination_and_do_not_leak_options(): void
    {
        [$user, $org] = $this->actor();
        for ($i = 0; $i < 23; $i++) {
            $this->record($user, $org, ['estimated_cost_microusd' => 11]);
        }
        $this->record($user, $org, ['feature' => 'daily_report_document', 'model' => 'gpt-6-luna', 'estimated_cost_microusd' => 500]);
        $this->record($user, $org, ['model' => 'different-model', 'estimated_cost_microusd' => 500]);
        $url = '/api/ai/costs?feature=work_report_analysis&model=gpt-6.1-sol';
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.summary.records', 23)
            ->assertJsonPath('data.summary.estimated_cost_microusd', 253)
            ->assertJsonPath('data.features.0.records', 23)->assertJsonCount(1, 'data.features')
            ->assertJsonPath('data.models.0.records', 23)->assertJsonCount(1, 'data.models')
            ->assertJsonPath('data.pagination.last_page', 2)->assertJsonCount(20, 'data.records');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(3, 'data.records')->assertJsonPath('data.pagination.page', 2);
        $this->getJson($url.'&page=99')->assertOk()->assertJsonCount(3, 'data.records')->assertJsonPath('data.pagination.page', 2);
        $this->getJson('/api/ai/costs?feature=not_present')->assertOk()->assertJsonCount(0, 'data.records')->assertJsonPath('data.summary.records', 0);
    }

    public static function invalidQueries(): array
    {
        return array_map(fn ($query) => [$query], [
            'start_date=2026-12-03&end_date=2026-12-02', 'start_date=2026-08-31&end_date=2026-12-03',
            'end_date=2026-12-04', 'start_date=invalid', 'start_date=2026-02-30', 'end_date=',
            'feature[]=x', 'feature=bad%20feature', 'model[]=x', 'page=0', 'page=1.5', 'page=10001',
        ]);
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_queries_cannot_start_unbounded_scans(string $query): void
    {
        [$user] = $this->actor();
        $this->actingAs($user)->getJson('/api/ai/costs?'.$query)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_old_ranges_are_allowed_and_range_limit_is_inclusive(): void
    {
        [$user] = $this->actor();
        $this->actingAs($user)->getJson('/api/ai/costs?start_date=2025-01-01&end_date=2025-04-03')
            ->assertOk()->assertJsonCount(93, 'data.daily');
        $this->getJson('/api/ai/costs?start_date=2025-01-01&end_date=2025-04-04')->assertUnprocessable();
    }

    private function actor(string $role = 'ADMIN', string $scope = 'ORGANIZATION', bool $aiPermission = true, bool $membershipActive = true, bool $organizationActive = true): array
    {
        $user = User::factory()->create();
        $context = $this->createMembership($user, $membershipActive, $organizationActive);
        $roleId = $this->createRole($role);
        $this->attachRole($context['membership_id'], $roleId, true);
        if ($aiPermission) {
            $this->grantPermission($roleId, $this->createPermission('ai.insights.view'), null);
        }
        $this->grantPermission($roleId, $this->createPermission('reports.view'), $scope);

        return [$user, $context['organization_id'], $roleId];
    }

    private function record(User $user, int $org, array $values = [], string $environment = 'testing'): int
    {
        $period = AiBudgetPeriod::query()->firstOrCreate(['environment' => $environment, 'provider' => 'openai', 'billing_period' => '2026-12'], ['spent_cost_microusd' => 99999999, 'reserved_cost_microusd' => 88888888]);

        return DB::table('ai_usage_records')->insertGetId([...[
            'ai_budget_period_id' => $period->id, 'organization_id' => $org, 'requested_by_user_id' => $user->id,
            'feature' => 'work_report_analysis', 'model' => 'gpt-6.1-sol', 'status' => 'completed', 'provider' => 'openai',
            'request_fingerprint' => hash('sha256', (string) ++$this->sequence), 'reservation_version' => 1,
            'attempts' => 1, 'input_tokens' => 10, 'output_tokens' => 20, 'estimated_cost_microusd' => 0,
            'reserved_cost_microusd' => 0, 'started_at' => '2026-12-01 03:00:00',
            'response_payload' => 'invalid-ciphertext-private-content', 'created_at' => now(), 'updated_at' => now(),
        ], ...$values]);
    }
}
