<?php

namespace Tests\Feature;

use App\Models\AiBudgetPeriod;
use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\User;
use App\Services\AI\AiCostAlerts;
use App\Services\AI\AiCostLedger;
use App\Services\AI\AiCostWallet;
use App\Services\AI\AiGatewayRequest;
use App\Services\AI\OpenAiGateway;
use App\Services\Mail\MailConfiguration;
use App\Services\Mail\MailOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class AiCostAlertsTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $admin;

    private User $assistant;

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-04T03:00:00Z'));
        Http::preventStrayRequests();
        $this->admin = $this->person('ADMIN', 'admin-kps@gmail.com');
        $this->assistant = $this->person('EXECUTIVE_ASSISTANT', 'assistant-kps@gmail.com');
        $this->org = (int) $this->admin->defaultOrganizationMembership->organization_id;
        config(['kps_mail.enabled' => true, 'kps_mail.send_enabled' => true, 'kps_mail.transport' => 'gmail_api',
            'kps_mail.gmail.client_id' => 'fake-client', 'kps_mail.gmail.client_secret' => 'fake-secret',
            'kps_mail.gmail.redirect_uri' => 'https://backend.example.test/api/integrations/mail/google/callback', 'kps_mail.gmail.expected_email' => 'sender@gmail.com', 'kps_mail.frontend_url' => 'https://kps.example.test']);
        MailConnection::query()->create(['organization_id' => $this->org, 'provider' => 'gmail_api', 'status' => 'connected', 'email' => 'sender@gmail.com',
            'access_token' => 'fake-local-only', 'refresh_token' => 'fake-refresh', 'expires_at' => now()->addDay(), 'revision' => 1,
            'configuration_hash' => app(MailConfiguration::class)->fingerprint()]);
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'accepted-fake'])]);
    }

    private function person(string $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $member = $this->createMembership($user);
        $roleId = $this->createRole($role);
        $this->attachRole($member['membership_id'], $roleId, true);
        foreach (['ai.insights.view', 'reports.view'] as $permission) {
            DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $this->createPermission($permission)],
                ['data_scope' => 'ORGANIZATION', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $user;
    }

    private function settings(bool $enabled = true): array
    {
        return ['enabled' => $enabled, 'spike_min_usd' => '1.00', 'spike_multiplier' => 3, 'low_balance_usd' => '5.00', 'critical_balance_usd' => '2.00'];
    }

    private function charge(int $cost, ?string $at = null, ?int $org = null, string $env = 'testing'): void
    {
        $period = AiBudgetPeriod::query()->firstOrCreate(['environment' => $env, 'provider' => 'openai', 'billing_period' => '2026-12'], ['reserved_cost_microusd' => 0, 'spent_cost_microusd' => 0]);
        $id = DB::table('ai_usage_records')->insertGetId(['ai_budget_period_id' => $period->id, 'organization_id' => $org ?? $this->org,
            'requested_by_user_id' => $this->admin->id, 'feature' => 'work_report_analysis', 'request_fingerprint' => hash('sha256', (string) Str::uuid()),
            'status' => 'completed', 'provider' => 'openai', 'model' => 'fake-metadata', 'reservation_version' => 1, 'attempts' => 1,
            'input_tokens' => 10, 'output_tokens' => 10, 'reserved_cost_microusd' => 0, 'estimated_cost_microusd' => $cost,
            'started_at' => $at ?? now(), 'completed_at' => $at ?? now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_cost_charge_entries')->insert(['organization_id' => $org ?? $this->org, 'environment' => $env, 'ai_usage_record_id' => $id,
            'reservation_version' => 1, 'feature' => 'work_report_analysis', 'model' => 'fake-metadata', 'cost_microusd' => $cost, 'measured' => true, 'occurred_at' => $at ?? now()]);
    }

    public function test_settings_default_off_and_reads_never_call_ai_or_write(): void
    {
        $this->actingAs($this->admin)->getJson('/api/ai/cost-alerts')->assertOk()->assertJsonPath('data.settings.enabled', false)->assertJsonCount(2, 'data.recipients');
        $this->assertDatabaseCount('ai_cost_alert_settings', 0);
        app(AiCostAlerts::class)->tick();
        Http::assertNothingSent();
    }

    public function test_staff_and_scoped_manager_cannot_read_or_change_financial_settings(): void
    {
        $staff = $this->person('OFFICE_STAFF', 'staff@gmail.com');
        $this->actingAs($staff)->getJson('/api/ai/cost-alerts')->assertForbidden();
        $this->patchJson('/api/ai/cost-alerts', $this->settings())->assertForbidden();
        DB::table('role_permissions')->where('role_id', $this->createRole('ADMIN'))->update(['data_scope' => 'SELF']);
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/checkpoints', ['balance_usd' => '50', 'request_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_balance_checkpoint_replays_without_erasing_later_spend_and_topup_is_an_absolute_balance(): void
    {
        $this->charge(3000000);
        $payload = ['balance_usd' => '20.00', 'request_key' => (string) Str::uuid(), 'note' => 'Số dư sau nạp'];
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/checkpoints', $payload)->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 20000000);
        $this->charge(1500000);
        $this->postJson('/api/ai/cost-alerts/checkpoints', $payload)->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 18500000);
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 1);
        $this->postJson('/api/ai/cost-alerts/checkpoints', [...$payload, 'balance_usd' => '25'])->assertConflict();
        $this->postJson('/api/ai/cost-alerts/checkpoints', ['balance_usd' => '30.00', 'request_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 30000000);
        $this->charge(9000000, org: $this->createMembership(User::factory()->create(), organizationCode: 'OTHER')['organization_id']);
        $this->charge(9000000, env: 'staging');
        $this->getJson('/api/ai/cost-alerts')->assertOk()->assertJsonPath('data.balance.remaining_microusd', 30000000);
        Http::assertNothingSent();
    }

    public function test_low_and_critical_mail_go_only_to_admin_assistant_and_never_repeat_for_same_checkpoint(): void
    {
        $this->person('OWNER', 'owner@gmail.com');
        $this->person('HR_MANAGER', 'hr@gmail.com');
        app(AiCostAlerts::class)->save($this->admin, $this->settings());
        app(AiCostAlerts::class)->checkpoint($this->admin, ['balance_usd' => '4.00', 'request_key' => (string) Str::uuid()]);
        app(AiCostAlerts::class)->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 1);
        $this->assertSame(2, MailMessage::where('status', 'accepted')->count());
        $this->assertEqualsCanonicalizing([$this->admin->id, $this->assistant->id], MailMessage::pluck('recipient_user_id')->all());
        $mail = MailMessage::firstOrFail()->payload;
        $this->assertStringContainsString('ƯỚC TÍNH', $mail['text']);
        $this->assertStringContainsString('KHÔNG ĐỒNG BỘ TRỰC TIẾP', $mail['text']);
        $this->travel(6)->minutes();
        app(AiCostAlerts::class)->tick();
        Http::assertSentCount(2);
        $this->charge(2500000);
        $this->travel(6)->minutes();
        app(AiCostAlerts::class)->tick();
        $this->assertSame(1, DB::table('ai_cost_alerts')->where('kind', 'balance_critical')->count());
        $this->assertSame(2, DB::table('ai_cost_alerts')->whereIn('kind', ['balance_low', 'balance_critical'])->count());
    }

    public function test_spike_compares_seven_days_and_cooldown_and_max_three_events_prevent_spam(): void
    {
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        for ($i = 1; $i <= 7; $i++) {
            $this->charge(100000, now()->subDays($i)->format('Y-m-d H:i:s'));
        }
        $this->charge(999999);
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 0);
        $this->charge(1);
        $this->travel(6)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 1);
        $this->charge(1000000);
        $this->travel(6)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 1);
        $this->travel(61)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 2);
        $this->charge(2000000);
        $this->travel(61)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 3);
        $this->charge(8000000);
        $this->travel(61)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 3);
        Http::assertSentCount(6);
    }

    public function test_disabling_alerts_pauses_queued_mail_and_permission_is_rechecked_before_send(): void
    {
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $this->charge(2000000);
        config(['kps_mail.send_enabled' => false]);
        $service->tick();
        Http::assertNothingSent();
        config(['kps_mail.send_enabled' => true]);
        DB::table('membership_roles')->where('membership_id', $this->assistant->defaultOrganizationMembership->id)->delete();
        $service->tick();
        $this->assertSame(1, MailMessage::where('status', 'accepted')->count());
        $service->save($this->admin, $this->settings(false));
        $this->charge(5000000);
        $this->travel(61)->minutes();
        $service->tick();
        $this->assertDatabaseCount('ai_cost_alerts', 1);
        Http::assertSentCount(1);
    }

    public function test_missing_migration_does_not_break_cost_screen_or_gateway(): void
    {
        Schema::drop('ai_cost_alert_deliveries');
        $this->actingAs($this->admin)->getJson('/api/ai/cost-alerts')->assertOk()->assertJsonPath('data.schema_ready', false);
        $this->getJson('/api/ai/costs')->assertOk();
        $this->assertSame('migration_required', app(AiCostAlerts::class)->tick()['status']);
        Http::assertNothingSent();
    }

    public function test_gateway_ledger_retains_each_paid_execution_and_cache_and_rejection_do_not_charge_twice(): void
    {
        $settings = [...config('kps_ai'), 'api_key' => 'fake-key', 'base_url' => 'https://api.openai.test/v1', 'model' => 'fake-model',
            'monthly_budget_usd' => 50, 'input_usd_per_million_tokens' => 2, 'output_usd_per_million_tokens' => 10];
        Http::fake(['api.openai.test/*' => Http::response(['status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 100],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"summary":"verified"}']]]]])]);
        $gateway = new OpenAiGateway($settings);
        $request = new AiGatewayRequest($this->org, $this->admin->id, 'test_alert_charge', 'same-key', 'Summarize source', ['text' => 'Source'], 'test_alert_charge',
            ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary'], 'additionalProperties' => false], 100);
        $first = $gateway->respond($request);
        $this->assertTrue($gateway->cached($request)->cached);
        $this->assertSame(1200, AiCostLedger::total($this->org));
        $gateway->rejectCompletedResult($first->usageRecordId, 'AI_INVALID_SCHEMA');
        $gateway->respond($request);
        $this->assertSame(2400, AiCostLedger::total($this->org));
        $this->assertDatabaseCount('ai_cost_charge_entries', 2);
        $this->assertDatabaseCount('ai_usage_records', 1);
    }

    public function test_balance_separates_unknown_estimates_and_live_reservations_and_uses_vietnam_day(): void
    {
        $service = app(AiCostAlerts::class);
        $service->checkpoint($this->admin, ['balance_usd' => '10', 'request_key' => (string) Str::uuid()]);
        $this->charge(580000);
        DB::table('ai_cost_charge_entries')->update(['measured' => false]);
        $this->charge(0);
        DB::table('ai_usage_records')->latest('id')->limit(1)->update(['status' => 'running', 'reserved_cost_microusd' => 2000000]);
        $balance = $service->balance($this->org);
        $this->assertSame(9420000, $balance['remaining_microusd']);
        $this->assertSame(7420000, $balance['available_microusd']);
        $this->assertSame(580000, $balance['uncertain_microusd']);
        $this->charge(1000000, '2026-12-03 16:59:59');
        $this->charge(2000000, '2026-12-03 17:00:00');
        $this->assertSame(2580000, AiCostLedger::recent($this->org)['today_microusd']);
    }

    public function test_ambiguous_mail_is_not_sent_again_and_is_visible_as_attention(): void
    {
        $sends = 0;
        Http::fake(['https://gmail.googleapis.com/*' => function () use (&$sends) {
            $sends++;
            throw new ConnectionException('fake mail timeout');
        }]);
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $service->checkpoint($this->admin, ['balance_usd' => '4', 'request_key' => (string) Str::uuid()]);
        $service->tick();
        $this->assertSame(2, $sends);
        $this->assertSame(2, MailMessage::where('status', 'unknown')->count());
        $this->travel(6)->minutes();
        $service->tick();
        $this->assertSame(2, $sends);
        $this->actingAs($this->admin)->getJson('/api/ai/cost-alerts')->assertOk()->assertJsonPath('data.alerts.0.attention', 2);
    }

    public function test_already_queued_mail_rechecks_disabled_setting_and_recipient_role_before_transport(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $service->checkpoint($this->admin, ['balance_usd' => '4', 'request_key' => (string) Str::uuid()]);
        $service->tick();
        Http::assertSentCount(2);
        $message = MailMessage::where('recipient_user_id', $this->assistant->id)->firstOrFail();
        $this->assertSame('queued', $message->status);
        $service->save($this->admin, $this->settings(false));
        $this->travel(3)->minutes();
        app(MailOutbox::class)->process($message->id);
        $this->assertSame('queued', $message->refresh()->status);
        $this->assertSame(1, $message->attempts);
        $service->save($this->admin, $this->settings());
        DB::table('membership_roles')->where('membership_id', $this->assistant->defaultOrganizationMembership->id)->delete();
        app(MailOutbox::class)->process($message->id);
        $this->assertSame('failed', $message->refresh()->status);
        $this->assertSame('AI_COST_ALERT_ACCESS_REVOKED', $message->error_code);
        Http::assertSentCount(2);
    }

    public function test_validation_rejects_bad_money_and_inverted_thresholds_without_changes(): void
    {
        $this->actingAs($this->admin)->patchJson('/api/ai/cost-alerts', [...$this->settings(), 'spike_min_usd' => '-1'])->assertUnprocessable();
        $this->patchJson('/api/ai/cost-alerts', [...$this->settings(), 'critical_balance_usd' => '10'])->assertUnprocessable();
        $this->postJson('/api/ai/cost-alerts/checkpoints', ['balance_usd' => '1e6', 'request_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('ai_cost_alert_settings', 0);
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 0);
        $this->assertSame(1000001, AiCostLedger::microusd('1.000001'));
        $this->assertSame(-1000001, AiCostLedger::microusd('-1.000001'));
        $this->postJson('/api/ai/cost-alerts/checkpoints', ['balance_usd' => '-0.50', 'request_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.balance.remaining_microusd', -500000);
        Http::assertNothingSent();
    }

    public function test_financial_mail_content_remains_private_after_ai_cost_access_is_revoked(): void
    {
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $service->checkpoint($this->admin, ['balance_usd' => '4', 'request_key' => (string) Str::uuid()]);
        $service->tick();
        $message = MailMessage::firstOrFail();
        $this->actingAs($this->admin)->getJson('/api/integrations/mail/messages/'.$message->id.'/content')->assertOk();
        DB::table('role_permissions')->where('role_id', $this->createRole('ADMIN'))->update(['data_scope' => 'SELF']);
        $this->getJson('/api/integrations/mail/messages/'.$message->id.'/content')->assertForbidden();
    }

    public function test_a_new_billing_checkpoint_cancels_unsent_low_balance_alerts_from_the_old_checkpoint(): void
    {
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $service->checkpoint($this->admin, ['balance_usd' => '4', 'request_key' => (string) Str::uuid()]);
        config(['kps_mail.send_enabled' => false]);
        $service->tick();
        $this->assertSame(2, DB::table('ai_cost_alert_deliveries')->where('status', 'waiting')->count());
        $service->checkpoint($this->admin, ['balance_usd' => '20', 'request_key' => (string) Str::uuid()]);
        config(['kps_mail.send_enabled' => true]);
        $this->travel(6)->minutes();
        $service->tick();
        $this->assertSame(2, DB::table('ai_cost_alert_deliveries')->where('status', 'cancelled')->count());
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public function test_existing_outbox_messages_cannot_send_a_low_balance_warning_after_a_topup_checkpoint(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        $service = app(AiCostAlerts::class);
        $service->save($this->admin, $this->settings());
        $service->checkpoint($this->admin, ['balance_usd' => '4', 'request_key' => (string) Str::uuid()]);
        $service->tick();
        Http::assertSentCount(2);
        $service->checkpoint($this->admin, ['balance_usd' => '20', 'request_key' => (string) Str::uuid()]);
        $this->travel(3)->minutes();
        foreach (MailMessage::all() as $message) {
            app(MailOutbox::class)->process($message->id);
            $this->assertSame('failed', $message->refresh()->status);
            $this->assertSame('AI_COST_ALERT_ACCESS_REVOKED', $message->error_code);
        }
        Http::assertSentCount(2);
    }

    private function walletInput(string $kind, string $amount, ?int $point, string $note = 'Đối chiếu Billing'): array
    {
        return ['kind' => $kind, 'amount_usd' => $amount, 'expected_checkpoint_id' => $point, 'note' => $note, 'request_key' => (string) Str::uuid()];
    }

    public function test_wallet_topup_adds_on_server_after_new_spend_and_replay_never_adds_twice(): void
    {
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('reconcile', '1.20', null))->assertCreated();
        $point = (int) DB::table('ai_cost_balance_checkpoints')->max('id');
        $input = $this->walletInput('topup', '10.00', $point, 'Nạp 10 USD');
        $this->charge(123456); // New usage after opening the form must not be lost.
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $input)->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 11076544);
        $this->charge(100000);
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $input)->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 10976544);
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 2);
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', [...$input, 'amount_usd' => '20'])->assertConflict();
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 2);
        Http::assertNothingSent();
    }

    public function test_wallet_reconcile_records_adjustment_and_rejects_a_stale_manual_reference(): void
    {
        $wallet = app(AiCostWallet::class);
        $wallet->record($this->admin, $this->walletInput('reconcile', '1.20', null));
        $point = (int) DB::table('ai_cost_balance_checkpoints')->max('id');
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '10', $point))->assertCreated()->assertJsonPath('data.balance.remaining_microusd', 11200000);
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('reconcile', '10.95', $point))->assertConflict();
        $point = (int) DB::table('ai_cost_balance_checkpoints')->max('id');
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('reconcile', '10.95', $point, ''))->assertUnprocessable();
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('reconcile', '10.95', $point))->assertCreated()
            ->assertJsonPath('data.wallet_history.entries.0.kind', 'reconcile')
            ->assertJsonPath('data.wallet_history.entries.0.delta_microusd', -250000)
            ->assertJsonPath('data.wallet_history.entries.0.balance_before_microusd', 11200000)
            ->assertJsonPath('data.wallet_history.entries.0.balance_after_microusd', 10950000);
        $this->assertDatabaseCount('ai_cost_charge_entries', 0);
        Http::assertNothingSent();
    }

    public function test_topup_keeps_original_billing_verification_age_and_running_reservations_separate(): void
    {
        $this->travel(-8)->days();
        app(AiCostAlerts::class)->checkpoint($this->admin, ['balance_usd' => '5', 'request_key' => (string) Str::uuid()]);
        $this->travel(8)->days();
        $this->charge(3800000);
        DB::table('ai_cost_charge_entries')->update(['measured' => false]);
        $this->charge(0);
        DB::table('ai_usage_records')->latest('id')->limit(1)->update(['status' => 'running', 'reserved_cost_microusd' => 200000]);
        $point = (int) DB::table('ai_cost_balance_checkpoints')->max('id');
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '10', $point))->assertCreated()
            ->assertJsonPath('data.balance.remaining_microusd', 11200000)->assertJsonPath('data.balance.available_microusd', 11000000)
            ->assertJsonPath('data.balance.reserved_microusd', 200000)->assertJsonPath('data.balance.stale', true)
            ->assertJsonPath('data.balance.uncertain_microusd', 3800000);
    }

    public function test_wallet_history_uses_ledger_order_and_preserves_balances_across_cursor_pages(): void
    {
        $this->charge(400000); // Before setup: no fabricated remaining balance.
        $wallet = app(AiCostWallet::class);
        $wallet->record($this->admin, $this->walletInput('reconcile', '1.20', null));
        for ($i = 0; $i < 12; $i++) {
            $wallet->record($this->admin, $this->walletInput('topup', '1', (int) DB::table('ai_cost_balance_checkpoints')->max('id')));
            $this->charge(100000);
        }
        $foreign = $this->createMembership(User::factory()->create(), organizationCode: 'WALLET_OTHER')['organization_id'];
        $this->charge(999000000, org: $foreign);
        $this->charge(888000000, env: 'staging');
        $first = $this->actingAs($this->admin)->getJson('/api/ai/cost-alerts/wallet-history')->assertOk()->json('data');
        $this->assertCount(20, $first['entries']);
        $this->assertSame(12000000, $first['entries'][0]['balance_after_microusd']);
        $this->assertSame(-100000, $first['entries'][0]['delta_microusd']);
        $second = $this->getJson('/api/ai/cost-alerts/wallet-history?cursor='.urlencode($first['next_cursor']))->assertOk()->json('data');
        $this->assertCount(6, $second['entries']);
        $this->assertNull($second['next_cursor']);
        $this->assertSame([], array_intersect(array_column($first['entries'], 'id'), array_column($second['entries'], 'id')));
        $this->assertNull($second['entries'][5]['balance_after_microusd']);
        $this->assertSame('initial', $second['entries'][4]['kind']);
        Http::assertNothingSent();
    }

    public function test_wallet_rejects_topup_before_setup_negative_topup_and_unauthorized_access(): void
    {
        $this->actingAs($this->admin)->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '10', null))->assertUnprocessable();
        app(AiCostAlerts::class)->checkpoint($this->admin, ['balance_usd' => '2', 'request_key' => (string) Str::uuid()]);
        $point = (int) DB::table('ai_cost_balance_checkpoints')->max('id');
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '-1', $point))->assertUnprocessable();
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '0', $point))->assertUnprocessable();
        $this->actingAs($this->person('HR_MANAGER', 'wallet-hr@gmail.com'))->getJson('/api/ai/cost-alerts/wallet-history')->assertForbidden();
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('topup', '10', $point))->assertForbidden();
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 1);
    }

    public function test_missing_wallet_extension_disables_alerts_gracefully_without_partial_writes(): void
    {
        Schema::table('ai_cost_balance_checkpoints', fn ($table) => $table->dropColumn('input_microusd'));
        $this->actingAs($this->admin)->getJson('/api/ai/cost-alerts')->assertOk()->assertJsonPath('data.schema_ready', false);
        $this->postJson('/api/ai/cost-alerts/wallet-transactions', $this->walletInput('reconcile', '10', null))->assertStatus(503);
        $this->assertDatabaseCount('ai_cost_balance_checkpoints', 0);
        Http::assertNothingSent();
    }
}
