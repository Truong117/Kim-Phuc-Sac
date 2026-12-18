<?php

namespace Tests\Feature;

use App\Models\MailConnection;
use App\Models\User;
use App\Services\Mail\MailConfiguration;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WebsiteLeadIntegrationTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private const KEY = 'wordpress-staging-test';

    // Test fixture only; no deployment credentials are used by these tests.
    private const SECRET = 'wordpress-unit-test-secret-with-more-than-thirty-two-characters';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'website_leads.enabled' => true,
            'website_leads.key_id' => self::KEY,
            'website_leads.secret' => self::SECRET,
            'website_leads.source' => 'wordpress_staging',
            'website_leads.organization_code' => 'KPS',
            'website_leads.mail_enabled' => false,
            'website_leads.test_recipient' => 'recipient@example.test',
            'kps_mail.frontend_url' => 'https://internal.example.test',
        ]);
        $this->seed(AuthorizationSeeder::class);
    }

    private function member(string $role = 'SALES_STAFF', ?string $email = null, string $organization = 'KPS'): User
    {
        $user = User::factory()->create($email === null ? [] : ['email' => $email]);
        $membership = $this->createMembership($user, organizationCode: $organization);
        $this->attachRole($membership['membership_id'], $this->createRole($role));

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'schema_version' => 1,
            'event_id' => (string) Str::uuid(),
            'wp_record_id' => 234,
            'created_at' => now()->toIso8601String(),
            'name' => 'Khách thử nghiệm',
            'phone' => '0901234567',
            'product_slug' => 'b5-serum',
            'product_name' => 'B5 Serum',
            'consent' => true,
            'is_test' => true,
        ], $overrides);
    }

    private function signed(string $action, array $payload = [], ?int $timestamp = null, ?string $signature = null): TestResponse
    {
        $path = '/api/inbound/wordpress/'.$action;
        $body = json_encode($payload === [] ? (object) [] : $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp ??= now()->timestamp;
        $signature ??= hash_hmac('sha256', $timestamp."\nPOST\n".$path."\n".hash('sha256', $body), self::SECRET);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KPS_KEY_ID' => self::KEY,
            'HTTP_X_KPS_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_KPS_SIGNATURE' => $signature,
        ], $body);
    }

    private function configure(User $owner): void
    {
        $revision = $this->signed('status')->assertSuccessful()->json('data.revision');
        $this->signed('configure', ['assignee_user_id' => $owner->id, 'expected_revision' => $revision])
            ->assertSuccessful()->assertJsonPath('data.assignee.id', $owner->id);
    }

    private function enableMail(User $owner): void
    {
        config([
            'website_leads.mail_enabled' => true,
            'website_leads.frontend_url' => 'https://internal.example.test',
            'kps_mail.enabled' => true,
            'kps_mail.send_enabled' => true,
            'kps_mail.transport' => 'gmail_api',
            'kps_mail.gmail.client_id' => 'website-test-client',
            'kps_mail.gmail.client_secret' => 'website-test-secret',
            'kps_mail.gmail.redirect_uri' => 'https://backend.example.test/api/integrations/mail/google/callback',
            'kps_mail.gmail.expected_email' => 'kimphucsac@gmail.com',
        ]);
        MailConnection::query()->create([
            'organization_id' => $owner->defaultOrganizationMembership->organization_id,
            'provider' => 'gmail_api',
            'status' => 'connected',
            'email' => 'kimphucsac@gmail.com',
            'access_token' => 'website-test-access',
            'refresh_token' => 'website-test-refresh',
            'expires_at' => now()->addHour(),
            'revision' => 1,
            'configuration_hash' => app(MailConfiguration::class)->fingerprint(),
        ]);
    }

    public function test_ingress_rejects_unsigned_invalid_and_stale_signatures_without_storing_customer_data(): void
    {
        $payload = $this->payload();
        $this->postJson('/api/inbound/wordpress/consultations', $payload)->assertUnauthorized();
        $this->signed('consultations', $payload, signature: str_repeat('0', 64))->assertUnauthorized();
        $this->signed('consultations', $payload, now()->subSeconds(301)->timestamp)->assertUnauthorized();
        $this->signed('consultations', $payload, now()->addSeconds(301)->timestamp)->assertUnauthorized();
        $this->assertDatabaseCount('website_leads', 0);
        Http::assertNothingSent();
    }

    public function test_signature_binds_the_exact_json_body_and_action_path(): void
    {
        $timestamp = now()->timestamp;
        $statusSignature = hash_hmac('sha256', $timestamp."\nPOST\n/api/inbound/wordpress/status\n".hash('sha256', '{}'), self::SECRET);
        $this->signed('consultations', $this->payload(), $timestamp, $statusSignature)->assertUnauthorized();
        $original = $this->payload();
        $originalBody = json_encode($original, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $timestamp."\nPOST\n/api/inbound/wordpress/consultations\n".hash('sha256', $originalBody), self::SECRET);
        $this->signed('consultations', array_replace($original, ['phone' => '0909999999']), $timestamp, $signature)->assertUnauthorized();
        $this->assertDatabaseCount('website_leads', 0);
    }

    public function test_ingress_feature_switch_and_environment_marker_fail_closed(): void
    {
        config(['website_leads.enabled' => false]);
        $this->signed('status')->assertStatus(503);
        config(['website_leads.enabled' => true, 'environment_safety.database_environment' => 'production']);
        $this->signed('consultations', $this->payload())->assertStatus(503);
        $this->assertDatabaseCount('website_leads', 0);
        Http::assertNothingSent();
    }

    public function test_remote_environment_requires_https_even_for_a_valid_signature(): void
    {
        config(['app.env' => 'staging', 'environment_safety.database_environment' => 'staging']);
        $this->app->instance('env', 'staging');
        $this->signed('status')->assertForbidden();
        $this->assertDatabaseCount('website_leads', 0);
    }

    public function test_body_size_and_json_validation_are_bounded_before_any_write(): void
    {
        $this->signed('consultations', $this->payload(['name' => str_repeat('a', 33000)]))->assertStatus(413);
        $this->assertDatabaseCount('website_leads', 0);
        $this->assertDatabaseCount('user_notifications', 0);
    }

    public function test_valid_consultation_is_durable_and_duplicate_delivery_does_not_duplicate_notification(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $payload = $this->payload();
        $receipt = $this->signed('consultations', $payload)->assertSuccessful()->json('data');
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.id', $receipt['id']);
        $this->signed('consultations', array_reverse($payload, true))->assertSuccessful()->assertJsonPath('data.id', $receipt['id']);
        $this->assertDatabaseCount('website_leads', 1);
        $this->assertDatabaseHas('website_leads', ['id' => $receipt['id'], 'source' => 'wordpress_staging', 'status' => 'NEW']);
        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('user_notifications', [
            'recipient_user_id' => $owner->id,
            'actor_user_id' => null,
            'type' => 'WEBSITE_CONSULTATION',
            'reference_type' => 'WEBSITE_LEAD',
            'reference_id' => $receipt['id'],
        ]);
        Http::assertNothingSent();
    }

    public function test_same_event_with_different_content_conflicts_but_same_phone_can_make_a_new_request(): void
    {
        $this->configure($this->member(email: 'recipient@example.test'));
        $payload = $this->payload();
        $this->signed('consultations', $payload)->assertSuccessful();
        $this->signed('consultations', array_replace($payload, ['product_name' => 'Changed']))->assertConflict();
        $this->signed('consultations', array_replace($payload, ['event_id' => (string) Str::uuid(), 'wp_record_id' => 235]))->assertSuccessful();
        $this->assertDatabaseCount('website_leads', 2);
        $this->assertDatabaseCount('user_notifications', 2);
    }

    public function test_missing_consent_and_invalid_phone_do_not_create_leads_or_notifications(): void
    {
        $this->configure($this->member(email: 'recipient@example.test'));
        $this->signed('consultations', $this->payload(['consent' => false]))->assertUnprocessable();
        $this->signed('consultations', $this->payload(['phone' => '<script>']))->assertUnprocessable();
        $this->assertDatabaseCount('website_leads', 0);
        $this->assertDatabaseCount('user_notifications', 0);
    }

    public function test_route_revision_prevents_stale_configuration_and_only_eligible_members_can_be_selected(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $spa = $this->member('KPS_SPA_STAFF');
        $foreign = $this->member('ADMIN', organization: 'OTHER');
        $initial = $this->signed('status')->assertSuccessful()->json('data');
        $this->signed('configure', ['assignee_user_id' => $owner->id, 'expected_revision' => $initial['revision']])->assertSuccessful();
        $this->signed('configure', ['assignee_user_id' => $owner->id, 'expected_revision' => $initial['revision']])->assertConflict();
        foreach ([$spa, $foreign] as $invalid) {
            $revision = $this->signed('status')->assertSuccessful()->json('data.revision');
            $this->signed('configure', ['assignee_user_id' => $invalid->id, 'expected_revision' => $revision])->assertUnprocessable();
        }
        $this->signed('status')->assertSuccessful()->assertJsonPath('data.assignee.id', $owner->id);
    }

    public function test_sale_sees_only_own_leads_and_spa_has_no_access_even_with_customer_permission(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $other = $this->member();
        $spa = $this->member('KPS_SPA_MANAGER');
        $manager = $this->member('SALES_MANAGER');
        $this->configure($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');

        $this->actingAs($owner)->getJson('/api/website-leads')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/website-leads/'.$id)->assertOk()->assertJsonPath('data.id', $id);
        $this->actingAs($other)->getJson('/api/website-leads')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/website-leads/'.$id)->assertNotFound();
        $this->actingAs($spa)->getJson('/api/website-leads/capabilities')->assertOk()->assertJsonPath('data.can_view', false);
        $this->getJson('/api/website-leads')->assertForbidden();
        $this->getJson('/api/website-leads/'.$id)->assertForbidden();
        $this->actingAs($manager)->getJson('/api/website-leads')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_navigation_exposes_website_requests_only_when_enabled_and_authorized(): void
    {
        $sale = $this->member();
        $spa = $this->member('KPS_SPA_MANAGER');
        $enabled = $this->actingAs($sale)->getJson('/api/navigation')->assertOk()->json('items');
        $this->assertContains('website-leads', $enabled);
        config(['website_leads.enabled' => false]);
        $disabled = $this->getJson('/api/navigation')->assertOk()->json('items');
        $this->assertNotContains('website-leads', $disabled);
        config(['website_leads.enabled' => true]);
        $unauthorized = $this->actingAs($spa)->getJson('/api/navigation')->assertOk()->json('items');
        $this->assertNotContains('website-leads', $unauthorized);
    }

    public function test_reading_a_lead_or_notification_does_not_change_consultation_status(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $payload = $this->payload();
        $id = $this->signed('consultations', $payload)->assertSuccessful()->json('data.id');
        $this->actingAs($owner)->getJson('/api/website-leads/'.$id)->assertOk()->assertJsonPath('data.status', 'NEW');
        $notification = DB::table('user_notifications')->where('reference_id', $id)->value('id');
        $this->patchJson('/api/notifications/'.$notification.'/read')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'status' => 'NEW']);
        $this->patchJson('/api/website-leads/'.$id, ['status' => 'IN_PROGRESS', 'note' => 'Đã gọi tư vấn'])->assertOk()->assertJsonPath('data.status', 'IN_PROGRESS');
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.status', 'IN_PROGRESS');
        $this->patchJson('/api/website-leads/'.$id, ['status' => 'COMPLETED'])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->assertDatabaseCount('user_notifications', 1);
    }

    public function test_receipt_lookup_cannot_read_another_integrations_source(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        config(['website_leads.source' => 'different_integration']);
        $this->signed('receipts', ['ids' => [$id]])->assertSuccessful()->assertJsonCount(0, 'data');
    }

    public function test_inactive_designated_owner_keeps_new_requests_unassigned_until_valid_reconfiguration(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        DB::table('organization_memberships')->where('user_id', $owner->id)->update(['is_active' => false]);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->assertJsonPath('data.mail_status', 'waiting_assignment')->json('data.id');
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'assignee_user_id' => null, 'mail_status' => 'waiting_assignment']);
        $this->assertDatabaseCount('user_notifications', 0);
        DB::table('organization_memberships')->where('user_id', $owner->id)->update(['is_active' => true]);
        $this->configure($owner);
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'assignee_user_id' => $owner->id, 'mail_status' => 'queued']);
        $this->assertDatabaseCount('user_notifications', 1);
        Http::assertNothingSent();
    }

    public function test_staging_sends_only_to_the_allowed_test_user_and_preserves_one_logical_mail_on_replay(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $payload = $this->payload(['is_test' => false]);
        $id = $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.is_test', true)->json('data.id');
        Http::assertNothingSent();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'website-gmail-receipt'])]);
        $this->signed('process')->assertSuccessful();
        $this->signed('process')->assertSuccessful();
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.id', $id)->assertJsonPath('data.mail_status', 'accepted');
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'));

            return str_contains($mime, 'To: recipient@example.test')
                && ! str_contains($mime, 'Cc:')
                && ! str_contains($mime, 'Bcc:')
                && str_contains($mime, '[TEST]');
        });
        $this->assertDatabaseCount('website_leads', 1);
        $this->assertDatabaseCount('user_notifications', 1);
    }

    public function test_manager_filters_and_new_badge_respect_sales_scope_and_pagination(): void
    {
        $sale = $this->member(email: 'recipient@example.test');
        $other = $this->member();
        $assistant = $this->member('EXECUTIVE_ASSISTANT');
        $this->configure($sale);
        $url = '/api/website-leads';
        $first = $this->signed('consultations', $this->payload(['name' => 'Ngọc Mai', 'phone' => '0915566778']))->assertCreated()->json('data');
        for ($i = 0; $i < 6; $i++) {
            $this->signed('consultations', $this->payload())->assertCreated();
        }
        $this->actingAs($sale)->patchJson($url.'/'.$first['id'], ['status' => 'IN_PROGRESS'])->assertOk();
        $this->getJson($url.'/capabilities')->assertOk()->assertJsonPath('data.assignees', [])
            ->assertJsonPath('data.can_manage', false)->assertJsonPath('data.new_count', 6);
        $this->getJson($url.'?assignee_id='.$other->id)->assertForbidden();
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.per_page', 5);
        $this->actingAs($other)->getJson($url.'?q='.$first['code'])->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.new_count', 0);
        $this->actingAs($assistant)->getJson($url.'/capabilities')->assertOk()
            ->assertJsonPath('data.workflow_ready', true)->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_receive', false)->assertJsonPath('data.new_count', 6);
        foreach (['Mai', '155667', $first['code']] as $term) {
            $this->getJson($url.'?status=IN_PROGRESS&assignee_id='.$sale->id.'&q='.$term)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['id'])->assertJsonPath('meta.new_count', 6);
        }
        $this->getJson($url.'?q=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'?q=Serum')->assertOk()->assertJsonPath('meta.total', 7);
        $this->getJson($url.'?assignee_id=0')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('meta.new_count', 6);
        $this->getJson($url.'?status=OTHER')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_assignment_releases_only_the_selected_deferred_mail_once_and_preserves_the_default_route(): void
    {
        $manager = $this->member('ADMIN');
        $sale = $this->member(email: 'recipient@example.test');
        $other = $this->member();
        $this->enableMail($sale);
        $payload = $this->payload();
        $id = $this->signed('consultations', $payload)->assertCreated()->assertJsonPath('data.mail_status', 'waiting_assignment')->json('data.id');
        $next = $this->signed('consultations', $this->payload())->assertCreated()->json('data.id');
        $url = '/api/website-leads/'.$id;
        $this->actingAs($manager)->getJson('/api/website-leads?assignee_id=0')->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson($url, ['assignee_user_id' => $other->id])->assertConflict();
        $this->assertDatabaseCount('user_notifications', 0);
        $this->patchJson($url, ['assignee_user_id' => $sale->id, 'expected_revision' => 0])->assertOk()
            ->assertJsonPath('data.mail_status', 'queued')->assertJsonPath('data.history.0.assignee_name', $sale->name);
        $this->patchJson($url, ['assignee_user_id' => $other->id])->assertConflict();
        $this->signed('status')->assertSuccessful()->assertJsonPath('data.assignee', null)->assertJsonPath('data.revision', 0);
        $this->assertDatabaseHas('website_leads', ['id' => $next, 'assignee_user_id' => null, 'mail_status' => 'waiting_assignment']);
        Http::assertNothingSent();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'website-gmail-receipt'])]);
        $this->signed('process')->assertSuccessful();
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.mail_status', 'accepted');
        $this->signed('process')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseCount('website_lead_events', 1);
    }

    public function test_reassignment_after_delivery_is_internal_scoped_and_keeps_the_original_receipt_and_route(): void
    {
        $manager = $this->member('SALES_MANAGER');
        $sale = $this->member(email: 'recipient@example.test');
        $other = $this->member();
        $spa = $this->member('KPS_SPA_STAFF');
        $foreign = $this->member('ADMIN', organization: 'OTHER');
        $inactive = $this->member();
        DB::table('organization_memberships')->where('user_id', $inactive->id)->update(['is_active' => false]);
        $this->configure($sale);
        $this->enableMail($sale);
        $payload = $this->payload();
        $id = $this->signed('consultations', $payload)->assertCreated()->json('data.id');
        $url = '/api/website-leads/'.$id;
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'gmail-id'])]);
        $this->signed('process')->assertSuccessful();
        $mail = DB::table('website_leads')->where('id', $id)->value('mail_payload');
        $this->actingAs($sale)->patchJson($url, ['assignee_user_id' => $other->id])->assertForbidden();
        $this->actingAs($other)->patchJson($url, ['status' => 'COMPLETED'])->assertNotFound();
        $options = $this->actingAs($manager)->getJson('/api/website-leads/capabilities')->assertOk()->json('data.assignees');
        $this->assertEqualsCanonicalizing([$manager->id, $sale->id, $other->id], array_column($options, 'id'));
        $this->assertSame([$sale->id], array_column(array_filter($options, fn ($opt) => $opt['mail_eligible']), 'id'));
        foreach ([$spa, $foreign, $inactive] as $invalid) {
            $this->patchJson($url, ['assignee_user_id' => $invalid->id])->assertUnprocessable();
        }
        $this->patchJson($url, ['assignee_user_id' => $other->id, 'status' => 'COMPLETED'])->assertUnprocessable();
        $this->patchJson($url, ['assignee_user_id' => $other->id, 'expected_revision' => 0])->assertOk()
            ->assertJsonPath('data.assignee.id', $other->id)->assertJsonPath('data.history.0.actor_name', $manager->name)
            ->assertJsonPath('data.history.0.action', 'ASSIGNED')->assertJsonPath('data.revision', 1);
        $this->patchJson($url, ['assignee_user_id' => $other->id])->assertOk()->assertJsonPath('data.revision', 1);
        $this->actingAs($sale)->getJson($url)->assertNotFound();
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('data.mail_status', 'accepted');
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.mail_status', 'accepted');
        $this->signed('status')->assertSuccessful()->assertJsonPath('data.assignee.id', $sale->id);
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_payload' => $mail, 'mail_provider_message_id' => 'gmail-id', 'mail_attempts' => 1]);
        $this->assertDatabaseCount('user_notifications', 2);
        $this->assertDatabaseCount('website_lead_events', 1);
        Http::assertSentCount(1);
    }

    public function test_declined_status_and_notes_are_versioned_privately_and_compatible_with_wordpress_v1(): void
    {
        $sale = $this->member(email: 'recipient@example.test');
        $this->configure($sale);
        $payload = $this->payload();
        $id = $this->signed('consultations', $payload)->assertCreated()->json('data.id');
        $url = '/api/website-leads/'.$id;
        $this->actingAs($sale)->patchJson($url, ['status' => 'IN_PROGRESS', 'note' => 'Đã gọi', 'expected_revision' => 0])->assertOk();
        $this->patchJson($url, ['status' => 'COMPLETED', 'expected_revision' => 0])->assertConflict();
        $this->patchJson($url, ['status' => 'NO_INTEREST', 'note' => 'Chưa có nhu cầu', 'expected_revision' => 1])->assertOk()
            ->assertJsonPath('data.status', 'NO_INTEREST')->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.history.0.status', 'NO_INTEREST')->assertJsonPath('data.history.0.note', 'Chưa có nhu cầu')
            ->assertJsonPath('data.history.1.action', 'UPDATED')->assertJsonPath('data.history.1.note', 'Đã gọi');
        $this->getJson('/api/website-leads?status=NO_INTEREST')->assertOk()->assertJsonPath('meta.new_count', 0);
        $this->signed('consultations', $payload)->assertSuccessful()->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonMissingPath('data.note')->assertJsonMissingPath('data.history')->assertJsonMissingPath('data.crm');
        $this->signed('receipts', ['ids' => [$id]])->assertSuccessful()->assertJsonPath('data.0.status', 'COMPLETED');
        $this->assertDatabaseCount('website_lead_events', 2);
        Http::assertNothingSent();
    }

    public function test_pending_workflow_migration_preserves_ingress_and_reads_but_blocks_untracked_mutations(): void
    {
        (require database_path('migrations/2026_12_18_000000_add_website_lead_workflow.php'))->down();
        $sale = $this->member(email: 'recipient@example.test');
        $this->configure($sale);
        $id = $this->signed('consultations', $this->payload())->assertCreated()->json('data.id');
        $this->actingAs($sale)->getJson('/api/website-leads/capabilities')->assertOk()->assertJsonPath('data.workflow_ready', false);
        $url = '/api/website-leads/'.$id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.history', [])->assertJsonPath('data.crm.blocked', true);
        $this->patchJson($url, ['status' => 'IN_PROGRESS'])->assertStatus(503);
        $this->postJson($url.'/customer')->assertStatus(503);
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'status' => 'NEW', 'mail_status' => 'queued']);
        Http::assertNothingSent();
    }

    public function test_unknown_send_outcome_is_retained_and_never_retried_by_later_process_calls(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 503)]);
        $this->signed('process')->assertSuccessful();
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'unknown', 'mail_attempts' => 1]);
        $this->assertDatabaseCount('user_notifications', 1);
        Http::assertSentCount(1);
    }

    public function test_definite_rate_limit_retries_only_when_due_and_is_bounded(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        $this->signed('process')->assertSuccessful();
        $this->signed('process')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'queued', 'mail_attempts' => 1]);
        for ($attempt = 2; $attempt <= 3; $attempt++) {
            DB::table('website_leads')->where('id', $id)->update(['mail_available_at' => now()->subMinute()]);
            $this->signed('process')->assertSuccessful();
        }
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'failed', 'mail_attempts' => 3]);
        Http::assertSentCount(3);
    }

    public function test_pending_delivery_rechecks_recipient_email_before_sending(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        $owner->update(['email' => 'changed@example.test']);
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'failed', 'mail_error_code' => 'RECIPIENT_CHANGED_OR_ACCESS_REVOKED']);
        $this->assertDatabaseCount('user_notifications', 1);
        Http::assertNothingSent();
    }

    public function test_disabling_mail_preserves_the_request_and_notification_without_sending(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        config(['website_leads.mail_enabled' => false]);
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'queued', 'mail_attempts' => 0]);
        $this->assertDatabaseCount('user_notifications', 1);
        Http::assertNothingSent();
    }

    public function test_interrupted_sending_is_marked_unknown_instead_of_requeued(): void
    {
        $owner = $this->member(email: 'recipient@example.test');
        $this->configure($owner);
        $this->enableMail($owner);
        $id = $this->signed('consultations', $this->payload())->assertSuccessful()->json('data.id');
        DB::table('website_leads')->where('id', $id)->update([
            'mail_status' => 'sending', 'mail_started_at' => now()->subMinutes(6), 'mail_attempts' => 1,
        ]);
        $this->actingAs($this->member('OWNER'))->patchJson('/api/website-leads/'.$id, ['assignee_user_id' => $this->member()->id])->assertConflict();
        $this->signed('process')->assertSuccessful();
        $this->assertDatabaseHas('website_leads', ['id' => $id, 'mail_status' => 'unknown', 'mail_attempts' => 1]);
        Http::assertNothingSent();
    }
}
