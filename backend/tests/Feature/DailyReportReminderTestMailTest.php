<?php

namespace Tests\Feature;

use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\ReportHoliday;
use App\Models\User;
use App\Services\Mail\DailyReportReminders;
use App\Services\Mail\MailConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class DailyReportReminderTestMailTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $owner;

    private User $staff;

    private int $org;

    private const URL = '/api/integrations/mail/reminder-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->at('2026-12-07 09:00:00');
        $this->owner = $this->person('OWNER', 'owner.kps@gmail.com');
        $this->staff = $this->person('OFFICE_STAFF', 'staff.kps@gmail.com');
        $this->org = (int) $this->owner->defaultOrganizationMembership->organization_id;
        config(['reports.timezone' => 'Asia/Ho_Chi_Minh', 'reports.cutoff_time' => '23:00',
            'report_reminders.enabled' => false, 'report_reminders.actor_user_id' => 0,
            'kps_mail.enabled' => true, 'kps_mail.send_enabled' => true, 'kps_mail.transport' => 'gmail_api',
            'kps_mail.gmail.client_id' => 'fake-client', 'kps_mail.gmail.client_secret' => 'fake-secret',
            'kps_mail.gmail.redirect_uri' => 'https://api.example.test/api/integrations/mail/google/callback',
            'kps_mail.gmail.expected_email' => 'sender@gmail.com', 'kps_mail.frontend_url' => 'https://kps.example.test']);
        MailConnection::query()->create(['organization_id' => $this->org, 'provider' => 'gmail_api', 'status' => 'connected', 'email' => 'sender@gmail.com',
            'access_token' => 'fake-local-only', 'refresh_token' => 'fake-refresh', 'expires_at' => now()->addDays(30), 'revision' => 1,
            'configuration_hash' => app(MailConfiguration::class)->fingerprint()]);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'accepted-fake'])]);
    }

    private function person(string $role, string $email, string $org = 'KPS'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $m = $this->createMembership($user, organizationCode: $org);
        $this->attachRole($m['membership_id'], $this->createRole($role), true);

        return $user;
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Ho_Chi_Minh'));
    }

    private function input(?User $recipient = null): array
    {
        return ['recipient_user_id' => ($recipient ?? $this->staff)->id, 'request_key' => (string) Str::uuid(),
            'preview_fingerprint' => $this->actingAs($this->owner)->getJson(self::URL.'/preview')->assertOk()->json('data.fingerprint')];
    }

    private function providerStatus(int $status): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response($status === 200 ? ['id' => 'fake-accepted'] : [], $status)]);
    }

    public function test_preview_is_server_owned_read_only_and_does_not_require_enabling_automation(): void
    {
        $this->actingAs($this->owner)->getJson(self::URL.'/preview')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.subject', '[KPS] [GỬI THỬ] Nhắc báo cáo ngày 07/12/2026 trước 23:00');
        $this->assertDatabaseCount('mail_messages', 0);
        $this->assertDatabaseCount('ai_usage_records', 0);
        Http::assertNothingSent();
    }

    public static function manualTimes(): array
    {
        return [['2026-12-07 09:00:00'], ['2026-12-07 22:30:00'], ['2026-12-07 23:01:00'], ['2026-12-13 09:00:00']];
    }

    #[DataProvider('manualTimes')]
    public function test_one_test_mail_can_be_sent_any_hour_including_sunday_and_after_cutoff(string $time): void
    {
        $this->at($time);
        $input = $this->input();
        $this->postJson(self::URL, $input)->assertAccepted()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.kind', 'report_reminder_test');
        $mail = MailMessage::firstOrFail();
        $this->assertSame('staff.kps@gmail.com', $mail->payload['to']);
        $this->assertStringContainsString('không xác nhận anh/chị đang thiếu báo cáo', $mail->payload['text']);
        $this->assertStringContainsString('https://kps.example.test/reports/new', $mail->payload['text']);
        $this->assertArrayNotHasKey('cc', $mail->payload);
        $this->assertDatabaseCount('daily_reports', 0);
        $this->assertDatabaseCount('ai_usage_records', 0);
        Http::assertSentCount(1);
    }

    public function test_already_reported_owner_can_receive_a_test_even_on_an_active_holiday(): void
    {
        DB::table('daily_reports')->insert(['organization_id' => $this->org, 'user_id' => $this->owner->id, 'report_date' => '2026-12-07', 'locked_at' => now()->addHours(14), 'created_at' => now(), 'updated_at' => now()]);
        ReportHoliday::create(['organization_id' => $this->org, 'name' => 'Ngày nghỉ', 'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'is_active' => true, 'created_by' => $this->owner->id, 'updated_by' => $this->owner->id]);
        $this->postJson(self::URL, $this->input($this->owner))->assertAccepted()->assertJsonPath('data.status', 'accepted');
        $this->assertDatabaseCount('daily_reports', 1);
        $this->assertSame('23:00', config('reports.cutoff_time'));
        Http::assertSentCount(1);
    }

    public function test_owner_admin_and_assistant_have_the_existing_mail_permission_but_staff_and_hr_do_not(): void
    {
        foreach (['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT', 'OFFICE_STAFF', 'HR_MANAGER'] as $role) {
            $actor = $this->person($role, strtolower($role).'@gmail.com');
            $response = $this->actingAs($actor)->getJson(self::URL.'/preview');
            if (in_array($role, ['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT'], true)) {
                $response->assertOk();
            } else {
                $response->assertForbidden();
                $this->postJson(self::URL, ['recipient_user_id' => $this->staff->id, 'request_key' => (string) Str::uuid(), 'preview_fingerprint' => str_repeat('a', 64)])->assertForbidden();
            }
        }
        Http::assertNothingSent();
    }

    public function test_unauthenticated_requests_cannot_read_preview_or_send(): void
    {
        $this->getJson(self::URL.'/preview')->assertUnauthorized();
        $this->postJson(self::URL, [])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_single_recipient_and_server_template_cannot_be_overridden(): void
    {
        foreach (['recipients', 'to', 'email', 'cc', 'bcc', 'subject', 'body', 'html', 'kind', 'organization_id', 'provider', 'reminder_context'] as $field) {
            $this->postJson(self::URL, [...$this->input(), $field => 'forged'])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public static function invalidRecipients(): array
    {
        return [['inactive'], ['nondefault'], ['other_org'], ['placeholder'], ['invalid']];
    }

    #[DataProvider('invalidRecipients')]
    public function test_ineligible_recipient_cannot_receive_test(string $reason): void
    {
        if ($reason === 'inactive' || $reason === 'nondefault') {
            $this->staff->defaultOrganizationMembership->update([$reason === 'inactive' ? 'is_active' : 'is_default' => false]);
        } elseif ($reason === 'other_org') {
            $this->staff = $this->person('OFFICE_STAFF', 'other@gmail.com', 'OTHER');
        } else {
            $this->staff->update(['email' => $reason === 'placeholder' ? 'staff@kps.local' : 'invalid-address']);
        }
        $this->postJson(self::URL, $this->input())->assertUnprocessable();
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public function test_stale_preview_is_rejected_before_queueing(): void
    {
        $input = $this->input();
        config(['reports.cutoff_time' => '22:30']);
        $this->postJson(self::URL, $input)->assertUnprocessable()->assertJsonValidationErrors('preview_fingerprint');
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public function test_same_key_replays_without_resending_even_after_day_or_configuration_changes(): void
    {
        $input = $this->input();
        $this->postJson(self::URL, $input)->assertAccepted();
        $this->at('2026-12-08 09:00:00');
        config(['reports.cutoff_time' => '22:00']);
        $this->postJson(self::URL, $input)->assertAccepted()->assertJsonPath('data.status', 'accepted');
        $this->assertDatabaseCount('mail_messages', 1);
        Http::assertSentCount(1);
        $this->postJson(self::URL, [...$input, 'recipient_user_id' => $this->owner->id])->assertConflict();
    }

    public function test_durable_cooldown_limits_new_keys_but_allows_explicit_new_test_after_one_minute(): void
    {
        $this->postJson(self::URL, $this->input())->assertAccepted();
        $next = $this->input($this->owner);
        $this->postJson(self::URL, $next)->assertStatus(429);
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        $this->postJson(self::URL, $next)->assertAccepted();
        Http::assertSentCount(2);
    }

    public function test_status_is_read_only_and_unknown_result_never_resends(): void
    {
        $this->providerStatus(503);
        $input = $this->input();
        $response = $this->postJson(self::URL, $input)->assertAccepted()->assertJsonPath('data.status', 'unknown');
        $this->getJson(self::URL.'/'.$input['request_key'])->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->postJson(self::URL, $input)->assertAccepted()->assertJsonPath('data.status', 'unknown');
        $this->postJson(self::URL.'/'.$response->json('data.id').'/process')->assertAccepted()->assertJsonPath('data.status', 'unknown');
        Http::assertSentCount(1);
    }

    public function test_status_is_private_to_the_requesting_actor_and_kind(): void
    {
        $input = $this->input();
        $id = $this->postJson(self::URL, $input)->assertAccepted()->json('data.id');
        $other = $this->person('ADMIN', 'admin@gmail.com');
        $this->actingAs($other)->getJson(self::URL.'/'.$input['request_key'])->assertNotFound();
        $this->postJson(self::URL.'/'.$id.'/process')->assertNotFound();
        $this->actingAs($this->owner)->getJson('/api/integrations/mail/messages/'.$id.'/content')->assertNotFound();
        $this->getJson('/api/integrations/mail')->assertOk()->assertJsonPath('data.history.0.kind', 'report_reminder_test');
        Http::assertSentCount(1);
    }

    public function test_queued_test_expires_after_ten_minutes_instead_of_sending_later(): void
    {
        $this->providerStatus(429);
        $id = $this->postJson(self::URL, $this->input())->assertAccepted()->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->travel(10)->minutes();
        $this->postJson(self::URL.'/'.$id.'/process')->assertAccepted()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.error_code', 'REPORT_REMINDER_TEST_EXPIRED');
        Http::assertSentCount(1);
    }

    public function test_final_guard_rechecks_expiry_after_oauth_refresh(): void
    {
        MailConnection::query()->update(['expires_at' => now()->subMinute()]);
        Http::fake(['https://oauth2.googleapis.com/token' => function () {
            $this->travel(11)->minutes();

            return Http::response(['access_token' => 'fake-refreshed', 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => 'https://www.googleapis.com/auth/gmail.send']);
        }]);
        $this->postJson(self::URL, $this->input())->assertAccepted()->assertJsonPath('data.status', 'cancelled');
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'messages/send'));
    }

    public function test_recipient_address_and_sender_access_are_rechecked_on_retry(): void
    {
        $this->providerStatus(429);
        $id = $this->postJson(self::URL, $this->input())->assertAccepted()->json('data.id');
        $this->staff->update(['email' => 'changed@gmail.com']);
        $this->travel(61)->seconds();
        $this->postJson(self::URL.'/'.$id.'/process')->assertAccepted()->assertJsonPath('data.status', 'cancelled');
        Http::assertSentCount(1);
    }

    public function test_manual_test_does_not_consume_or_expand_automatic_reminders(): void
    {
        $this->postJson(self::URL, $this->input())->assertAccepted();
        config(['report_reminders.enabled' => true, 'report_reminders.actor_user_id' => $this->owner->id]);
        $this->at('2026-12-07 22:00:00');
        app(DailyReportReminders::class)->tick();
        $this->assertSame(1, MailMessage::where('kind', 'report_reminder')->count());
        $this->assertSame(1, MailMessage::where('kind', 'report_reminder_test')->count());
        Http::assertSentCount(2);
        $this->at('2026-12-07 23:01:00');
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(2);
    }

    public function test_mail_switch_off_or_disconnected_gmail_blocks_test_without_sending(): void
    {
        $input = $this->input();
        config(['kps_mail.send_enabled' => false]);
        $this->postJson(self::URL, $input)->assertStatus(503);
        config(['kps_mail.send_enabled' => true]);
        MailConnection::query()->update(['status' => 'disconnected']);
        $this->postJson(self::URL, $input)->assertConflict();
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }
}
