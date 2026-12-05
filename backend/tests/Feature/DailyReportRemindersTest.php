<?php

namespace Tests\Feature;

use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\ReportHoliday;
use App\Models\User;
use App\Services\Mail\DailyReportReminders;
use App\Services\Mail\MailConfiguration;
use App\Services\Mail\MailOutbox;
use App\Services\ReportClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class DailyReportRemindersTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $actor;

    private User $alice;

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-05 21:59:00');
        $this->actor = $this->person('OWNER', 'owner.kps@gmail.com');
        $this->alice = $this->person('OFFICE_STAFF', 'alice.kps@gmail.com');
        $this->org = (int) $this->actor->defaultOrganizationMembership->organization_id;
        config(['reports.timezone' => 'Asia/Ho_Chi_Minh', 'reports.cutoff_time' => '23:00',
            'report_reminders.enabled' => true, 'report_reminders.actor_user_id' => $this->actor->id,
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

    private function at(string $time, string $timezone = 'Asia/Ho_Chi_Minh'): void
    {
        $this->travelTo(CarbonImmutable::parse($time, $timezone));
    }

    private function person(string $role, string $email, bool $active = true, bool $default = true, string $organization = 'KPS'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $m = $this->createMembership($user, membershipIsActive: $active, isDefault: $default, organizationCode: $organization);
        $this->attachRole($m['membership_id'], $this->createRole($role), true);

        return $user;
    }

    private function report(User $user, string $date = '2026-12-05', ?int $organization = null): void
    {
        DB::table('daily_reports')->insert(['organization_id' => $organization ?? $this->org, 'user_id' => $user->id,
            'report_date' => $date, 'locked_at' => app(ReportClock::class)->cutoffForDate($date), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function queue(): MailMessage
    {
        $this->at('2026-12-05 22:00:00');

        return app(DailyReportReminders::class)->queue($this->actor, (int) $this->alice->id, '2026-12-05');
    }

    public function test_default_switch_is_off_and_disabled_tick_has_no_side_effects(): void
    {
        $defaults = require base_path('config/report_reminders.php');
        $this->assertFalse($defaults['enabled']);
        config(['report_reminders.enabled' => false]);
        $this->at('2026-12-05 22:15:00');
        $this->assertSame('disabled', app(DailyReportReminders::class)->tick()['status']);
        $this->assertDatabaseCount('mail_messages', 0);
        Http::assertNothingSent();
    }

    public static function windowCases(): array
    {
        return [
            'one second too early' => ['21:59:59', false],
            'exactly one hour before' => ['22:00:00', true],
            'free server wakes late in window' => ['22:47:31', true],
            'last second before cutoff' => ['22:59:59', true],
            'exact cutoff excluded' => ['23:00:00', false],
            'late wake excluded' => ['23:05:00', false],
        ];
    }

    #[DataProvider('windowCases')]
    public function test_only_sends_inside_the_half_open_window(string $time, bool $send): void
    {
        $this->at('2026-12-05 '.$time);
        app(DailyReportReminders::class)->tick();
        $this->assertSame((int) $send, MailMessage::where('status', 'accepted')->count());
        Http::assertSentCount((int) $send);
        $this->assertDatabaseCount('ai_usage_records', 0);
        $this->assertDatabaseCount('work_report_analyses', 0);
    }

    public function test_repeated_and_overlapping_ticks_send_once_and_each_new_day_has_its_own_key(): void
    {
        // A second tick enters while Gmail is handling the first tick's POST.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => function () {
            app(DailyReportReminders::class)->tick();

            return Http::response(['id' => 'accepted']);
        }]);
        $this->at('2026-12-05 22:00:00');
        app(DailyReportReminders::class)->tick();
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('mail_messages', 1);
        $mail = MailMessage::firstOrFail();
        $this->assertSame('alice.kps@gmail.com', $mail->payload['to']);
        $this->assertStringContainsString('05/12/2026', $mail->payload['text']);
        $this->assertStringContainsString('trước 23:00', $mail->payload['text']);
        $this->assertStringContainsString('https://kps.example.test/reports/new', $mail->payload['text']);
        $this->assertArrayNotHasKey('cc', $mail->payload);
        $this->assertArrayNotHasKey('bcc', $mail->payload);
        $this->at('2026-12-07 22:00:00');
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('mail_messages', 2);
    }

    public function test_uses_configured_timezone_and_cutoff_instead_of_host_time(): void
    {
        config(['reports.timezone' => 'Asia/Tokyo', 'reports.cutoff_time' => '08:30']);
        $this->at('2026-12-06 22:30:00', 'UTC'); // Monday 07:30 in Tokyo.
        app(DailyReportReminders::class)->tick();
        $message = MailMessage::firstOrFail();
        $this->assertSame('2026-12-07', $message->payload['reminder_context']['report_date']);
        $this->assertStringContainsString('trước 08:30 ngày 07/12/2026', $message->payload['text']);
        Http::assertSentCount(1);
    }

    public function test_only_expected_active_missing_people_with_real_email_receive_reminders(): void
    {
        $this->person('OWNER', 'other-owner@gmail.com');
        $this->person('OFFICE_STAFF', 'inactive@gmail.com', active: false);
        $this->person('OFFICE_STAFF', 'nondefault@gmail.com', default: false);
        $this->person('OFFICE_STAFF', 'placeholder@kps.local');
        $this->person('OFFICE_STAFF', 'placeholder@example.com');
        $this->person('OFFICE_STAFF', 'invalid-address');
        $this->person('OFFICE_STAFF', 'other-org@gmail.com', organization: 'OTHER');
        $submitted = $this->person('SALES_STAFF', 'submitted@gmail.com');
        $this->report($submitted); // Saved report counts regardless of work-item completion.
        $this->report($this->alice, '2026-12-04'); // Yesterday does not count for today.
        $this->person('EXECUTIVE_ASSISTANT', 'assistant@gmail.com');
        $this->person('HR_MANAGER', 'hr@gmail.com');
        $this->person('ADMIN', 'admin@gmail.com');
        $this->at('2026-12-05 22:15:00');
        app(DailyReportReminders::class)->tick();
        $this->assertEqualsCanonicalizing(['alice.kps@gmail.com', 'assistant@gmail.com', 'hr@gmail.com', 'admin@gmail.com'],
            MailMessage::all()->map(fn ($m) => $m->payload['to'])->all());
        Http::assertSentCount(4);
    }

    public function test_sunday_and_active_holiday_skip_but_deleted_holidays_do_not_block(): void
    {
        $this->at('2026-12-06 22:00:00');
        $this->assertSame('non_reporting_day', app(DailyReportReminders::class)->tick()['status']);
        $this->at('2026-12-05 22:00:00');
        $holiday = ReportHoliday::create(['organization_id' => $this->org, 'name' => 'Ngày nghỉ', 'start_date' => '2026-12-05', 'end_date' => '2026-12-05', 'is_active' => true,
            'created_by' => $this->actor->id, 'updated_by' => $this->actor->id]);
        app(DailyReportReminders::class)->tick();
        Http::assertNothingSent();
        $holiday->delete();
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(1);
    }

    public function test_report_is_scoped_to_the_current_organization(): void
    {
        $other = $this->createMembership(User::factory()->create(), organizationCode: 'OTHER');
        $this->report($this->alice, organization: $other['organization_id']);
        $this->at('2026-12-05 22:00:00');
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(1);
    }

    public static function changesBeforeSend(): array
    {
        return array_map(fn ($change) => [$change], ['report_saved', 'inactive', 'nondefault', 'became_owner', 'holiday', 'email', 'sender', 'sender_role', 'organization', 'feature_off', 'mail_off', 'cutoff', 'environment']);
    }

    #[DataProvider('changesBeforeSend')]
    public function test_queued_mail_is_rechecked_and_cancelled_when_no_longer_eligible(string $change): void
    {
        $message = $this->queue();
        $membership = $this->alice->defaultOrganizationMembership;
        switch ($change) {
            case 'report_saved': $this->report($this->alice);
                break;
            case 'inactive': $membership->update(['is_active' => false]);
                break;
            case 'nondefault': $membership->update(['is_default' => false]);
                break;
            case 'became_owner': $this->attachRole($membership->id, $this->createRole('OWNER'));
                break;
            case 'holiday': ReportHoliday::create(['organization_id' => $this->org, 'name' => 'Ngày nghỉ', 'start_date' => '2026-12-05', 'end_date' => '2026-12-05', 'is_active' => true, 'created_by' => $this->actor->id, 'updated_by' => $this->actor->id]);
                break;
            case 'email': $this->alice->update(['email' => 'changed@gmail.com']);
                break;
            case 'sender': config(['report_reminders.actor_user_id' => 0]);
                break;
            case 'sender_role': DB::table('membership_roles')->where('membership_id', $this->actor->defaultOrganizationMembership->id)->delete();
                break;
            case 'organization': DB::table('organizations')->where('id', $this->org)->update(['is_active' => false]);
                break;
            case 'feature_off': config(['report_reminders.enabled' => false]);
                break;
            case 'mail_off': config(['kps_mail.send_enabled' => false]);
                break;
            case 'cutoff': config(['reports.cutoff_time' => '22:30']);
                break;
            case 'environment': config(['app.env' => 'staging']);
                break;
        }
        app(MailOutbox::class)->process($message->id);
        // The global mail stop pauses processing; the feature checker cancels it.
        if ($change === 'mail_off') {
            app(DailyReportReminders::class)->tick();
        }
        $this->assertSame('cancelled', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_outbox_cli_also_expires_queued_mail_at_exact_cutoff(): void
    {
        $message = $this->queue();
        $this->at('2026-12-05 23:00:00');
        $this->artisan('kps-mail:process')->assertSuccessful();
        $this->assertSame('REPORT_REMINDER_EXPIRED', $message->fresh()->error_code);
        $this->assertSame('cancelled', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_next_day_wakeup_cancels_old_queue_without_catchup_even_if_old_available_at_is_future(): void
    {
        $message = $this->queue();
        $message->update(['available_at' => now()->addDays(2)]);
        $this->at('2026-12-06 22:15:00');
        app(DailyReportReminders::class)->tick();
        $this->assertSame('cancelled', $message->fresh()->status);
        $this->assertDatabaseCount('mail_messages', 1);
        Http::assertNothingSent();
    }

    public static function refreshRaces(): array
    {
        return [['cutoff'], ['report_saved']];
    }

    #[DataProvider('refreshRaces')]
    public function test_final_guard_runs_after_token_refresh_and_before_gmail_send(string $race): void
    {
        $message = $this->queue();
        MailConnection::query()->update(['expires_at' => now()->subMinute()]);
        Http::fake(['https://oauth2.googleapis.com/token' => function () use ($race) {
            if ($race === 'cutoff') {
                $this->at('2026-12-05 23:00:00');
            } else {
                $this->report($this->alice);
            }

            return Http::response(['access_token' => 'refreshed-fake', 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => 'https://www.googleapis.com/auth/gmail.send']);
        }]);
        app(MailOutbox::class)->process($message->id);
        $this->assertSame('cancelled', $message->fresh()->status);
        Http::assertSentCount(1); // Only OAuth refresh; no send POST.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'messages/send'));
    }

    public function test_ambiguous_sends_and_interrupted_workers_are_never_repeated(): void
    {
        $message = $this->queue();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 503)]);
        app(DailyReportReminders::class)->tick();
        $this->assertSame('unknown', $message->fresh()->status);
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(1);
        // A crash after claiming a message may already have sent it.
        $message->update(['status' => 'sending', 'started_at' => now()->subMinutes(6)]);
        app(DailyReportReminders::class)->tick();
        $this->assertSame('PROCESS_INTERRUPTED', $message->fresh()->error_code);
        $this->assertSame('unknown', $message->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_rate_limit_retry_is_bounded_by_the_cutoff(): void
    {
        $message = $this->queue();
        $this->at('2026-12-05 22:59:20');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        app(DailyReportReminders::class)->tick();
        $this->assertSame('queued', $message->fresh()->status);
        $this->at('2026-12-05 23:00:20');
        app(DailyReportReminders::class)->tick();
        $this->assertSame('cancelled', $message->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_bounded_batches_drain_across_ticks_without_starving_later_people(): void
    {
        $this->person('OFFICE_STAFF', 'bob@gmail.com');
        $this->person('OFFICE_STAFF', 'carol@gmail.com');
        config(['report_reminders.max_messages_per_tick' => 1]);
        $this->at('2026-12-05 22:00:00');
        for ($i = 1; $i <= 3; $i++) {
            app(DailyReportReminders::class)->tick();
            Http::assertSentCount($i);
        }
    }

    public function test_batch_stops_when_cutoff_arrives_after_an_earlier_send(): void
    {
        $this->person('OFFICE_STAFF', 'bob@gmail.com');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://gmail.googleapis.com/*' => function () {
            $this->at('2026-12-05 23:00:00');

            return Http::response(['id' => 'accepted']);
        }]);
        $this->at('2026-12-05 22:59:58');
        app(DailyReportReminders::class)->tick();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('mail_messages', 1);
    }

    public function test_missing_schema_or_mail_configuration_never_calls_a_provider(): void
    {
        $this->at('2026-12-05 22:00:00');
        config(['kps_mail.gmail.client_secret' => null]);
        $this->assertSame('mail_not_ready', app(DailyReportReminders::class)->tick()['status']);
        Schema::rename('report_holidays', 'test_missing_report_holidays');
        try {
            $this->assertSame('migration_required', app(DailyReportReminders::class)->tick()['status']);
        } finally {
            Schema::rename('test_missing_report_holidays', 'report_holidays');
        }
        Http::assertNothingSent();
    }

    public function test_cancelled_reminder_keeps_its_daily_key_after_address_or_cutoff_changes(): void
    {
        $message = $this->queue();
        $this->alice->update(['email' => 'new.alice@gmail.com']);
        app(MailOutbox::class)->process($message->id);
        $this->assertSame('cancelled', $message->fresh()->status);
        config(['reports.cutoff_time' => '22:45']);
        app(DailyReportReminders::class)->tick();
        $this->assertDatabaseCount('mail_messages', 1);
        Http::assertNothingSent();
    }

    public function test_status_command_is_read_only_even_inside_the_send_window(): void
    {
        $message = $this->queue();
        $this->artisan('report-reminders:status')->assertSuccessful();
        $this->assertSame('queued', $message->fresh()->status);
        $this->assertSame(0, $message->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_reminders_are_visible_in_mail_history_but_cannot_be_replayed_through_compose(): void
    {
        $message = $this->queue();
        $this->actingAs($this->actor)->getJson('/api/integrations/mail')->assertOk()
            ->assertJsonPath('data.history.0.kind', 'report_reminder');
        $this->getJson('/api/integrations/mail/messages/'.$message->id)->assertNotFound();
        $this->postJson('/api/integrations/mail/messages/'.$message->id.'/process')->assertNotFound();
        Http::assertNothingSent();
    }
}
