<?php

namespace Tests\Feature;

use App\Jobs\SendFacebookSamplingAlert;
use App\Models\FacebookAnalyticsState;
use App\Models\IntegrationEntry;
use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\Mail\MailConfiguration;
use App\Services\Mail\MailHistoryAudit;
use App\Services\Mail\MailOutbox;
use App\Services\Social\Analytics\FacebookSamplingAlert;
use App\Services\Social\Analytics\FacebookSamplingPolicy;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class FacebookSamplingAlertTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private FacebookAnalyticsState $state;

    private User $admin;

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed(AuthorizationSeeder::class);
        config(['social_metrics.enabled' => true, 'facebook_analytics.enabled' => true,
            'facebook_analytics.auto_sample_enabled' => true, 'facebook_analytics.auto_sample_entry_ids' => [],
            'kps_mail.enabled' => true, 'kps_mail.send_enabled' => true, 'kps_mail.transport' => 'gmail_api',
            'kps_mail.test_recipients' => ['admin@kps.vn'], 'kps_mail.gmail.client_id' => 'fake', 'kps_mail.gmail.client_secret' => 'fake',
            'kps_mail.gmail.redirect_uri' => 'https://api.example.test/api/integrations/mail/google/callback',
            'kps_mail.gmail.expected_email' => 'mailer@example.test', 'kps_mail.frontend_url' => 'https://kps.example.test']);
        $this->admin = $this->person('ADMIN', 'admin@kps.vn');
        $this->org = (int) $this->admin->defaultOrganizationMembership->organization_id;
        $entry = IntegrationEntry::query()->create(['organization_id' => $this->org, 'kind' => 'social', 'platform' => 'facebook',
            'name' => 'KPS', 'url' => 'https://facebook.com/kps', 'url_hash' => hash('sha256', 'alerts'),
            'responsible_user_id' => $this->admin->id, 'enabled' => true]);
        $connection = SocialConnection::query()->create(['integration_entry_id' => $entry->id, 'organization_id' => $this->org,
            'page_id' => '100', 'page_name' => "Kim Phục Sắc\nhttps://other.test", 'access_token' => 'private-page-token',
            'status' => 'connected', 'connected_by' => $this->admin->id, 'revision' => 1]);
        $this->state = FacebookAnalyticsState::query()->create(['social_connection_id' => $connection->id, 'status' => 'failed',
            'error_code' => 'SOCIAL_RATE_LIMITED', 'counts' => ['mode' => 'scheduled'],
            'sampling_schedule' => ['failures' => 2, 'binding' => '1:'.$entry->refresh()->version.':'.$this->admin->id]]);
        MailConnection::query()->create(['organization_id' => $this->org, 'provider' => 'gmail_api', 'status' => 'connected',
            'email' => 'mailer@example.test', 'access_token' => 'private-mail-token', 'expires_at' => now()->addHour(), 'revision' => 1,
            'configuration_hash' => app(MailConfiguration::class)->fingerprint()]);
    }

    private function person(string $role, string $email, bool $active = true, string $org = 'KPS'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $member = $this->createMembership($user, membershipIsActive: $active, organizationCode: $org);
        $this->attachRole($member['membership_id'], $this->createRole($role));

        return $user;
    }

    private function pause(): void
    {
        DB::transaction(fn () => app(FacebookSamplingPolicy::class)->failed($this->state, 'SOCIAL_RATE_LIMITED'));
    }

    private function runAlert(): void
    {
        Queue::pushed(SendFacebookSamplingAlert::class)->first()->handle(app(FacebookSamplingAlert::class));
    }

    public function test_only_active_admins_with_page_access_receive_one_notification_for_the_incident(): void
    {
        $this->person('OWNER', 'owner@kps.vn');
        $this->person('EXECUTIVE_ASSISTANT', 'assistant@kps.vn');
        $this->person('ADMIN', 'other@kps.vn', org: 'OTHER');
        $this->person('ADMIN', 'inactive@kps.vn', false);
        $this->person('ADMIN', 'placeholder@example.test');
        $second = $this->person('OFFICE_STAFF', 'second@kps.vn');
        $this->attachRole($second->defaultOrganizationMembership->id, $this->createRole('ADMIN'));
        config(['kps_mail.test_recipients' => User::query()->pluck('email')->all()]);
        $this->person('ADMIN', 'outside-allowlist@kps.vn');
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'accepted-fake'])]);

        $this->pause();
        $this->pause();
        Queue::assertPushedOn('social-metrics', SendFacebookSamplingAlert::class);
        Queue::assertPushed(SendFacebookSamplingAlert::class, 1);
        Http::assertNothingSent();
        $this->runAlert();
        $this->runAlert();
        Http::assertSentCount(2);
        $messages = MailMessage::query()->get();
        $this->assertEqualsCanonicalizing([$this->admin->id, $second->id], $messages->pluck('recipient_user_id')->all());
        $audit = app(MailHistoryAudit::class)->forMessages($messages, $this->org);
        foreach ($messages as $message) {
            $this->assertSame('accepted', $message->status);
            $this->assertSame('automatic', $audit[$message->id]['source']);
            $this->assertSame(FacebookSamplingAlert::KIND, $audit[$message->id]['source_detail']);
            $this->assertStringContainsString('Kim Phục Sắc', $message->payload['text']);
            $this->assertStringContainsString('giới hạn tần suất', $message->payload['text']);
            $this->assertStringContainsString('giờ Việt Nam', $message->payload['text']);
            $this->assertStringContainsString('https://kps.example.test/social-analytics/facebook', $message->payload['text']);
            $this->assertStringNotContainsString('https://other.test', $message->payload['text']);
            $this->assertStringNotContainsString('private-page-token', $message->payload['text']);
        }
    }

    public function test_disabled_mail_or_rolled_back_pause_does_not_dispatch(): void
    {
        DB::beginTransaction();
        $this->pause();
        Queue::assertNothingPushed();
        DB::rollBack();
        $this->state->refresh();
        config(['kps_mail.send_enabled' => false]);
        $this->pause();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_queue_failure_does_not_undo_a_pause(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue unavailable'));
        $this->pause();
        $this->assertTrue($this->state->refresh()->sampling_schedule['paused']);
        Http::assertNothingSent();
    }

    public function test_old_incident_cannot_send_after_recovery_or_a_new_pause(): void
    {
        $this->pause();
        $this->state->update(['sampling_schedule' => ['paused' => false]]);
        $this->runAlert();
        $this->state->update(['sampling_schedule' => ['paused' => true, 'pause_id' => 'another-incident']]);
        $this->runAlert();
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public function test_changed_connection_invalidates_the_pause_notification(): void
    {
        $this->pause();
        SocialConnection::query()->whereKey($this->state->social_connection_id)->increment('revision');
        $this->runAlert();
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public function test_legacy_incident_uses_the_current_recovery_status_when_notifying(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'accepted-fake'])]);
        $this->pause();
        $this->state->update(['status' => 'queued', 'sampling_schedule' => [...$this->state->sampling_schedule, 'recovery_at' => null]]);
        $this->runAlert();
        $this->assertStringContainsString('đã tiếp nhận một lượt khôi phục', MailMessage::query()->sole()->payload['text']);
    }

    public function test_safe_provider_retry_rechecks_current_admin_rights_before_delivery(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        $this->pause();
        $this->runAlert();
        $mail = MailMessage::query()->sole();
        $this->assertSame('queued', $mail->status);
        $this->travel(2)->minutes();
        $this->admin->defaultOrganizationMembership->roles()->sync([$this->createRole('OWNER')]);
        app(MailOutbox::class)->process($mail->id);
        $this->assertSame('cancelled', $mail->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_unknown_provider_result_is_not_replayed(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 503)]);
        $this->pause();
        $this->runAlert();
        $this->travel(2)->minutes();
        $this->runAlert();
        $this->assertSame('unknown', MailMessage::query()->sole()->status);
        Http::assertSentCount(1);
    }

    public function test_recovery_during_token_refresh_cancels_the_send(): void
    {
        MailConnection::query()->sole()->update(['expires_at' => now()->subMinute(), 'refresh_token' => 'fake-refresh']);
        Http::fake(['https://oauth2.googleapis.com/token' => function () {
            $this->state->update(['sampling_schedule' => ['paused' => false]]);

            return Http::response(['access_token' => 'fake-refreshed', 'expires_in' => 3600]);
        }]);
        $this->pause();
        $this->runAlert();
        $this->assertSame('cancelled', MailMessage::query()->sole()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'messages/send'));
    }
}
