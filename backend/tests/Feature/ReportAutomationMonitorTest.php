<?php

namespace Tests\Feature;

use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\PersonalWeeklyMailDelivery;
use App\Models\ReportAutomationCycle;
use App\Models\ReportAutomationDelivery;
use App\Models\User;
use App\Models\WorkReportAnalysis;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class ReportAutomationMonitorTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09 03:00:00', 'UTC'));
        config(['report_automation.enabled' => false, 'report_automation.mail_enabled' => false, 'report_automation.personal_weekly_mail_enabled' => false,
            'kps_mail.enabled' => false, 'kps_mail.send_enabled' => false]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function actor(string $role = 'ADMIN', string $org = 'KPS'): User
    {
        $user = User::factory()->create();
        $member = $this->createMembership($user, organizationCode: $org);
        $this->attachRole($member['membership_id'], $this->createRole($role));

        return $user;
    }

    private function cycle(User $actor, string $end = '2026-12-08', string $kind = 'daily', array $overrides = []): ReportAutomationCycle
    {
        $date = CarbonImmutable::parse($end, 'Asia/Ho_Chi_Minh');

        return ReportAutomationCycle::create(array_replace(['organization_id' => $actor->defaultOrganizationMembership->organization_id,
            'actor_user_id' => $actor->id, 'kind' => $kind, 'end_date' => $end, 'status' => 'pending', 'mail_content' => ['body' => 'PRIVATE-FROZEN-MAIL'],
            'due_at' => $date->setTime(22, 0)->utc(), 'mail_due_at' => $date->addDay()->setTime(8, 0)->utc(),
            'source_closes_at' => $date->addDay()->setTime(22, 0)->utc(), 'next_check_at' => now()->subMinutes(3)], $overrides));
    }

    private function analysis(User $actor, ReportAutomationCycle $cycle, string $status = 'completed'): WorkReportAnalysis
    {
        return WorkReportAnalysis::create(['organization_id' => $cycle->organization_id, 'requested_by_user_id' => $actor->id,
            'cache_key' => hash('sha256', (string) Str::uuid()), 'scope_hash' => str_repeat('a', 64), 'source_hash' => str_repeat('b', 64),
            'start_date' => $cycle->end_date->subDays($cycle->kind === 'weekly' ? 6 : 0)->toDateString(), 'end_date' => $cycle->end_date,
            'days' => $cycle->kind === 'weekly' ? 7 : 1, 'status' => $status, 'snapshot' => ['private' => 'PRIVATE-REPORT-SOURCE'],
            'analysis_config' => ['private' => 'PRIVATE-CONFIG'], 'result' => ['private' => 'PRIVATE-AI-RESULT'], 'captured_at' => now()]);
    }

    private function message(User $actor, User $recipient, array $overrides = []): MailMessage
    {
        $org = $actor->defaultOrganizationMembership->organization_id;
        $connection = MailConnection::firstOrCreate(['organization_id' => $org], ['provider' => 'gmail_api', 'status' => 'disconnected', 'revision' => 1]);

        return MailMessage::create(array_replace(['organization_id' => $org, 'connection_id' => $connection->id, 'connection_revision' => 1,
            'created_by' => $actor->id, 'recipient_user_id' => $recipient->id, 'request_key' => (string) Str::uuid(), 'kind' => 'internal', 'provider' => 'gmail_api',
            'status' => 'accepted', 'attempts' => 1, 'available_at' => now(), 'accepted_at' => now(),
            'payload' => ['to' => 'sent-snapshot@example.test', 'subject' => 'PRIVATE-SUBJECT', 'text' => 'PRIVATE-BODY', 'report_context' => ['verification_key' => 'PRIVATE-KEY']]], $overrides));
    }

    private function delivery(ReportAutomationCycle $cycle, User $recipient, ?MailMessage $message = null, array $overrides = []): ReportAutomationDelivery
    {
        return ReportAutomationDelivery::create(array_replace(['cycle_id' => $cycle->id, 'recipient_user_id' => $recipient->id,
            'request_key' => (string) Str::uuid(), 'mail_message_id' => $message?->id, 'status' => 'pending'], $overrides));
    }

    private function url(array $input = []): string
    {
        return '/api/integrations/mail/automation?'.http_build_query(array_replace(['start_date' => '2026-11-01', 'end_date' => '2026-12-09'], $input));
    }

    public function test_owner_admin_assistant_can_read_with_switches_off_but_hr_staff_and_foreign_cycles_are_denied(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        $foreign = $this->actor(org: 'OTHER');
        $foreignCycle = $this->cycle($foreign);
        foreach (['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT', 'HR_MANAGER', 'OFFICE_STAFF'] as $role) {
            $user = $this->actor($role);
            $response = $this->actingAs($user)->getJson($this->url());
            if (in_array($role, ['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT'], true)) {
                $response->assertOk()->assertJsonCount(0, 'data.cycles')->assertJsonPath('data.automation_enabled', false);
                $this->getJson('/api/integrations/mail/automation/'.$foreignCycle->id.'/recipients')->assertNotFound();
            } else {
                $response->assertForbidden();
                $this->getJson('/api/integrations/mail/automation/'.$foreignCycle->id.'/recipients')->assertForbidden();
            }
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_listing_reads_live_ai_and_mail_outcomes_while_old_accepted_mail_remains_accepted(): void
    {
        $actor = $this->actor();
        $cycle = $this->cycle($actor, '2026-11-21', 'weekly', ['status' => 'running', 'mail_status' => 'pending']);
        $analysis = $this->analysis($actor, $cycle);
        $frozen = $this->analysis($actor, $cycle);
        $cycle->update(['analysis_id' => $analysis->id, 'mail_analysis_id' => $frozen->id, 'mail_frozen_at' => now()]);
        $mail = $this->message($actor, $actor);
        $this->delivery($cycle, $actor, $mail, ['status' => 'queued', 'error_code' => 'STALE-ERROR']);
        DB::table('organization_memberships')->where('user_id', $actor->id)->update(['is_active' => false]);
        $viewer = $this->actor('EXECUTIVE_ASSISTANT');
        $response = $this->actingAs($viewer)->getJson($this->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.cycles.0.ai_status', 'completed')->assertJsonPath('data.cycles.0.mail_status', 'accepted')
            ->assertJsonPath('data.cycles.0.analysis_id', $analysis->id)->assertJsonPath('data.cycles.0.mail_analysis_id', $frozen->id)
            ->assertJsonPath('data.cycles.0.start_date', '2026-11-15')->assertJsonPath('data.cycles.0.end_date', '2026-11-21')
            ->assertJsonPath('data.cycles.0.company', ['total' => 1, 'accepted' => 1, 'pending' => 0, 'skipped' => 0, 'attention' => 0])
            ->assertJsonPath('data.cycles.0.actor.name', $actor->name);
        $this->assertNoPrivateContent($response->getContent());
        $analysis->update(['status' => 'partial']);
        $this->getJson($this->url(['ai_status' => 'partial', 'mail_status' => 'accepted']))->assertOk()->assertJsonPath('data.summary.ai_attention', 1);
        $this->getJson('/api/integrations/mail/automation/'.$cycle->id.'/recipients')->assertOk()->assertJsonPath('data.recipients.0.error_code', null)
            ->assertJsonPath('data.recipients.0.email', 'sent-snapshot@example.test')->assertJsonPath('data.recipients.0.email_source', 'snapshot');
    }

    public function test_expiry_boundary_is_calendar_based_and_reading_never_cancels_or_retries_queued_mail(): void
    {
        $actor = $this->actor();
        $cycle = $this->cycle($actor, '2026-12-07');
        $mail = $this->message($actor, $actor, ['status' => 'queued', 'attempts' => 0, 'accepted_at' => null]);
        $this->delivery($cycle, $actor, $mail, ['status' => 'queued']);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 16:59:59', 'UTC'));
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.mail_status', 'pending');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 17:00:00', 'UTC'));
        $before = $mail->fresh()->getRawOriginal();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson($this->url(['mail_status' => 'expired']))->assertOk()->assertJsonPath('data.cycles.0.mail_status', 'expired')->assertJsonPath('data.summary.expired', 1);
        $this->getJson('/api/integrations/mail/automation/'.$cycle->id.'/recipients')->assertOk()->assertJsonPath('data.recipients.0.status', 'queued');
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($query) => preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)\b/i', $query['query']) === 1));
        DB::disableQueryLog();
        $this->assertSame($before, $mail->fresh()->getRawOriginal());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_weekly_boundary_and_ambiguous_send_preserve_attention_and_unlinked_skips_are_visible(): void
    {
        $actor = $this->actor();
        $cycle = $this->cycle($actor, '2026-11-28', 'weekly');
        $recipient = $this->actor('OFFICE_STAFF');
        $this->delivery($cycle, $recipient, null, ['status' => 'skipped', 'error_code' => 'REPORT_AUTOMATION_MAIL_EXPIRED']);
        $this->travelTo(CarbonImmutable::parse('2026-12-05 16:59:59', 'UTC'));
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.mail_status', 'waiting');
        $this->travelTo(CarbonImmutable::parse('2026-12-05 17:00:00', 'UTC'));
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.mail_status', 'expired');
        $mail = $this->message($actor, $actor, ['status' => 'sending', 'accepted_at' => null, 'started_at' => now()->subMinutes(6)]);
        $this->delivery($cycle, $actor, $mail);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.mail_status', 'attention')->assertJsonPath('data.cycles.0.company.attention', 1);
        $this->getJson('/api/integrations/mail/automation/'.$cycle->id.'/recipients')->assertOk()->assertJsonPath('data.recipients.0.status', 'skipped')
            ->assertJsonPath('data.recipients.0.message_id', null)->assertJsonPath('data.recipients.0.email_source', 'current')
            ->assertJsonPath('data.recipients.1.status', 'unknown')->assertJsonPath('data.recipients.1.error_code', 'PROCESS_INTERRUPTED');
        $this->assertSame('sending', $mail->fresh()->status);
    }

    public function test_personal_delivery_details_include_skips_and_are_separate_from_company_and_foreign_links(): void
    {
        $actor = $this->actor();
        $recipient = $this->actor('OFFICE_STAFF');
        $cycle = $this->cycle($actor, '2026-12-05', 'weekly');
        PersonalWeeklyMailDelivery::create(['organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'user_id' => $recipient->id,
            'end_date' => '2026-12-05', 'request_key' => (string) Str::uuid(), 'status' => 'skipped', 'error_code' => 'PERSONAL_MAIL_UNVERIFIED']);
        $foreign = $this->actor(org: 'OTHER');
        $foreignMail = $this->message($foreign, $foreign);
        $this->delivery($cycle, $actor, $foreignMail);
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.company.attention', 1)
            ->assertJsonPath('data.cycles.0.personal', ['total' => 1, 'accepted' => 0, 'pending' => 0, 'skipped' => 1, 'attention' => 0]);
        $this->getJson('/api/integrations/mail/automation/'.$cycle->id.'/recipients?audience=personal')->assertOk()->assertJsonCount(1, 'data.recipients')
            ->assertJsonPath('data.recipients.0.status', 'skipped')->assertJsonPath('data.recipients.0.error_code', 'PERSONAL_MAIL_UNVERIFIED');
        $response = $this->getJson('/api/integrations/mail/automation/'.$cycle->id.'/recipients')->assertOk()
            ->assertJsonPath('data.recipients.0.status', 'unknown')->assertJsonPath('data.recipients.0.error_code', 'MAIL_LINK_UNAVAILABLE')
            ->assertJsonPath('data.recipients.0.message_id', null);
        $this->assertStringNotContainsString($foreign->email, $response->getContent());
        $this->assertNoPrivateContent($response->getContent());
    }

    public function test_filters_counts_and_pagination_apply_to_full_filtered_periods_and_validate_the_93_day_bound(): void
    {
        $actor = $this->actor();
        foreach (range(1, 7) as $day) {
            $this->cycle($actor, '2026-12-0'.$day, overrides: ['status' => $day === 4 ? 'failed' : 'pending']);
        }
        $this->cycle($actor, '2026-12-05', 'weekly');
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonCount(5, 'data.cycles')->assertJsonPath('data.summary.total', 8)
            ->assertJsonPath('data.meta.last_page', 2)->assertJsonPath('data.meta.per_page', 5);
        $this->getJson($this->url(['page' => 999]))->assertOk()->assertJsonCount(3, 'data.cycles')->assertJsonPath('data.meta.page', 2);
        $this->getJson($this->url(['kind' => 'weekly']))->assertOk()->assertJsonCount(1, 'data.cycles')->assertJsonPath('data.summary.total', 1);
        $this->getJson($this->url(['ai_status' => 'failed']))->assertOk()->assertJsonPath('data.summary.total', 1)->assertJsonPath('data.cycles.0.end_date', '2026-12-04');
        $this->getJson($this->url(['start_date' => '2026-12-05', 'end_date' => '2026-12-05']))->assertOk()->assertJsonCount(2, 'data.cycles');
        $this->getJson($this->url(['start_date' => '2026-01-01', 'end_date' => '2026-04-03']))->assertOk();
        foreach ([['start_date' => '2026-01-01', 'end_date' => '2026-04-04'], ['start_date' => '2026-12-10'], ['kind' => 'monthly'], ['ai_status' => 'bad'], ['mail_status' => 'bad'], ['page' => 0], ['start_date' => '2026-02-30']] as $invalid) {
            $this->getJson($this->url($invalid))->assertUnprocessable();
        }
    }

    public function test_recipient_pagination_is_bounded_and_unknown_or_foreign_cycle_details_are_private(): void
    {
        $actor = $this->actor();
        $cycle = $this->cycle($actor);
        for ($index = 0; $index < 23; $index++) {
            $recipient = $this->actor('OFFICE_STAFF');
            $this->delivery($cycle, $recipient, null, ['status' => 'blocked', 'error_code' => 'REPORT_AUTOMATION_RECIPIENT_ACCESS_REQUIRED']);
        }
        $url = '/api/integrations/mail/automation/'.$cycle->id.'/recipients';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(20, 'data.recipients')->assertJsonPath('data.meta.total', 23);
        $this->getJson($url.'?page=999')->assertOk()->assertJsonCount(3, 'data.recipients')->assertJsonPath('data.meta.page', 2);
        $this->getJson($url.'?audience=other')->assertUnprocessable();
        $this->getJson('/api/integrations/mail/automation/999999/recipients')->assertNotFound();
        $this->getJson($url.'?audience=personal')->assertOk()->assertJsonCount(0, 'data.recipients');
    }

    public function test_empty_and_not_due_states_are_distinct_and_invalid_analysis_links_never_expose_foreign_data(): void
    {
        $actor = $this->actor();
        $future = $this->cycle($actor, '2026-12-09');
        $this->cycle($actor, '2026-12-08', overrides: ['status' => 'empty']);
        $foreign = $this->actor(org: 'OTHER');
        $foreignCycle = $this->cycle($foreign);
        $foreignAnalysis = $this->analysis($foreign, $foreignCycle);
        $this->cycle($actor, '2026-12-07', overrides: ['analysis_id' => $foreignAnalysis->id, 'status' => 'completed']);
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonPath('data.cycles.0.id', $future->id)->assertJsonPath('data.cycles.0.mail_status', 'not_due')
            ->assertJsonPath('data.cycles.1.mail_status', 'no_data')->assertJsonPath('data.cycles.2.ai_status', 'unknown')->assertJsonPath('data.cycles.2.analysis_id', null);
    }

    public function test_query_count_does_not_grow_per_cycle_and_missing_optional_tables_do_not_break_company_history(): void
    {
        $actor = $this->actor();
        $this->cycle($actor);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($actor)->getJson($this->url())->assertOk();
        $one = count(DB::getQueryLog());
        foreach (range(1, 7) as $day) {
            $this->cycle($actor, '2026-12-0'.$day);
        }
        DB::flushQueryLog();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.summary.total', 8);
        $this->assertLessThanOrEqual($one + 2, count(DB::getQueryLog()));
        DB::disableQueryLog();
        Schema::drop('personal_weekly_mail_deliveries');
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.personal_schema_ready', false)->assertJsonPath('data.cycles.0.personal', null);
    }

    public function test_unmigrated_monitor_is_a_readable_setup_state_and_has_no_mutating_routes(): void
    {
        $actor = $this->actor();
        Schema::drop('report_automation_deliveries');
        $this->actingAs($actor)->getJson($this->url())->assertOk()->assertJsonPath('data.schema_ready', false)->assertJsonCount(0, 'data.cycles');
        $this->getJson('/api/integrations/mail/automation/1/recipients')->assertStatus(409);
        $this->postJson('/api/integrations/mail/automation', [])->assertStatus(405);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function assertNoPrivateContent(string $content): void
    {
        foreach (['PRIVATE-FROZEN-MAIL', 'PRIVATE-REPORT-SOURCE', 'PRIVATE-AI-RESULT', 'PRIVATE-CONFIG', 'PRIVATE-SUBJECT', 'PRIVATE-BODY', 'PRIVATE-KEY', 'verification_key'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }
}
