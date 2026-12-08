<?php

namespace Tests\Feature;

use App\Models\MailConnection;
use App\Models\MailMessage;
use App\Models\PersonalWeeklyMailDelivery;
use App\Models\ReportAutomationCycle;
use App\Models\ReportAutomationDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class MailHistoryTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['kps_mail.enabled' => true, 'kps_mail.send_enabled' => false]);
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(3, 0));
    }

    private function actor(string $role = 'ADMIN', string $org = 'KPS'): User
    {
        $user = User::factory()->create();
        $membership = $this->createMembership($user, organizationCode: $org);
        $this->attachRole($membership['membership_id'], $this->createRole($role));

        return $user;
    }

    private function message(User $actor, User $recipient, array $overrides = [], array $context = []): MailMessage
    {
        $org = $actor->defaultOrganizationMembership->organization_id;
        $connection = MailConnection::firstOrCreate(['organization_id' => $org], ['provider' => 'gmail_api', 'status' => 'disconnected', 'revision' => 1]);

        return MailMessage::create(array_replace([
            'organization_id' => $org, 'connection_id' => $connection->id, 'connection_revision' => 1,
            'created_by' => $actor->id, 'recipient_user_id' => $recipient->id, 'request_key' => (string) Str::uuid(),
            'kind' => 'internal', 'provider' => 'gmail_api', 'status' => 'queued', 'attempts' => 0, 'available_at' => now(),
            'payload' => ['to' => 'snapshot@example.test', 'subject' => 'Báo cáo tuần 15–21/11/2026', 'text' => 'private-body', ...$context],
        ], $overrides));
    }

    private function cycle(User $actor, string $kind = 'weekly', string $end = '2026-11-21'): ReportAutomationCycle
    {
        return ReportAutomationCycle::create([
            'organization_id' => $actor->defaultOrganizationMembership->organization_id, 'actor_user_id' => $actor->id,
            'kind' => $kind, 'end_date' => $end, 'due_at' => '2026-11-21 16:00:00', 'source_closes_at' => '2026-11-21 17:00:00',
            'mail_due_at' => '2026-11-22 01:00:00', 'next_check_at' => now(),
        ]);
    }

    private function link(MailMessage $message, ReportAutomationCycle $cycle, ?int $recipient = null): void
    {
        ReportAutomationDelivery::create(['cycle_id' => $cycle->id, 'recipient_user_id' => $recipient ?? $message->recipient_user_id,
            'mail_message_id' => $message->id, 'request_key' => (string) Str::uuid()]);
    }

    public function test_history_explains_automatic_actor_period_and_actual_vs_scheduled_times_without_sending(): void
    {
        $viewer = $this->actor('EXECUTIVE_ASSISTANT');
        $sender = $this->actor('OWNER');
        $sender->update(['name' => 'Tài khoản lịch tự động']);
        $recipient = $this->actor('OFFICE_STAFF');
        $recipient->update(['name' => 'Người nhận']);
        $message = $this->message($sender, $recipient, ['status' => 'cancelled', 'error_code' => 'REPORT_AUTOMATION_MAIL_EXPIRED']);
        $this->link($message, $this->cycle($sender));
        // Historical attribution survives membership deactivation.
        DB::table('organization_memberships')->where('user_id', $sender->id)->update(['is_active' => false]);
        $before = $message->fresh()->getRawOriginal();
        $response = $this->actingAs($viewer)->getJson('/api/integrations/mail')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.history.0.audit.source', 'automatic')
            ->assertJsonPath('data.history.0.audit.source_detail', 'company_report')
            ->assertJsonPath('data.history.0.audit.created_by_name', 'Tài khoản lịch tự động')
            ->assertJsonPath('data.history.0.audit.recipient_name', 'Người nhận')
            ->assertJsonPath('data.history.0.recipient_email', 'snapshot@example.test')
            ->assertJsonPath('data.history.0.audit.period', ['kind' => 'weekly', 'start_date' => '2026-11-15', 'end_date' => '2026-11-21'])
            ->assertJsonPath('data.history.0.audit.scheduled_at', '2026-11-22T01:00:00+00:00')
            ->assertJsonPath('data.history.0.audit.expires_at', '2026-11-28T17:00:00+00:00')
            ->assertJsonPath('data.history.0.accepted_at', null)
            ->assertJsonPath('data.history.0.status', 'cancelled');
        $this->assertStringNotContainsString('private-body', $response->getContent());
        $this->assertStringNotContainsString('payload', $response->getContent());
        $this->assertSame($before, $message->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_daily_and_personal_weekly_periods_come_from_links_without_exposing_private_content(): void
    {
        $actor = $this->actor();
        $recipient = $this->actor('OFFICE_STAFF');
        $daily = $this->message($actor, $recipient, ['status' => 'accepted', 'attempts' => 1, 'started_at' => now()->subMinute(), 'accepted_at' => now()]);
        $this->link($daily, $this->cycle($actor, 'daily', '2026-11-20'));
        $weekly = $this->message($actor, $recipient, ['created_at' => now()->addSecond()], ['report_context' => ['purpose' => 'personal_weekly_report', 'delivery_id' => 1]]);
        $cycle = $this->cycle($actor);
        PersonalWeeklyMailDelivery::create(['organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id,
            'user_id' => $recipient->id, 'end_date' => '2026-11-21', 'request_key' => (string) Str::uuid(), 'mail_message_id' => $weekly->id]);
        $this->actingAs($actor)->getJson('/api/integrations/mail')->assertOk()
            ->assertJsonPath('data.history.0.audit.source_detail', 'personal_weekly_report')
            ->assertJsonPath('data.history.0.audit.period.start_date', '2026-11-15')
            ->assertJsonPath('data.history.1.audit.period', ['kind' => 'daily', 'start_date' => '2026-11-20', 'end_date' => '2026-11-20'])
            ->assertJsonPath('data.history.1.audit.attempts', 1)
            ->assertJsonPath('data.history.1.accepted_at', now()->toIso8601String())
            ->assertJsonMissingPath('data.history.0.audit.analysis_id')
            ->assertJsonMissingPath('data.history.0.audit.report_context');
    }

    public function test_classification_uses_server_context_not_subject_and_hides_verification_secrets(): void
    {
        $actor = $this->actor();
        $examples = [
            ['internal', [], 'manual', 'compose'],
            ['test', [], 'manual', 'connection_test'],
            ['report_reminder_test', ['reminder_context' => ['expires_at' => now()->toIso8601String()]], 'manual', 'reminder_test'],
            ['report_reminder', ['reminder_context' => ['report_date' => '2026-12-08', 'cutoff_at' => '2026-12-08T22:00:00+07:00']], 'automatic', 'report_reminder'],
            ['internal', ['ai_cost_alert_context' => ['delivery_id' => 2]], 'automatic', 'ai_cost_alert'],
            ['internal', ['report_context' => ['purpose' => 'report_email_verification', 'verification_key' => 'private-verification-key']], 'requested', 'verification'],
            ['internal', ['report_context' => ['purpose' => 'personal_weekly_report']], 'unknown', 'unknown'],
            ['new_kind', [], 'unknown', 'unknown'],
            ['report_reminder', ['reminder_context' => ['report_date' => '2026-13-99', 'cutoff_at' => 'invalid']], 'unknown', 'unknown'],
        ];
        foreach ($examples as $index => [$kind, $context, $source, $detail]) {
            $message = $this->message($actor, $actor, ['kind' => $kind, 'created_at' => now()->addSeconds($index)], $context);
            $response = $this->actingAs($actor)->getJson('/api/integrations/mail')->assertOk()
                ->assertJsonPath('data.history.0.id', $message->id)
                ->assertJsonPath('data.history.0.audit.source', $source)
                ->assertJsonPath('data.history.0.audit.source_detail', $detail);
            if ($kind === 'report_reminder' && $source === 'automatic') {
                $response->assertJsonPath('data.history.0.audit.period.end_date', '2026-12-08')
                    ->assertJsonPath('data.history.0.audit.scheduled_at', '2026-12-08T21:00:00+07:00');
            } else {
                $response->assertJsonPath('data.history.0.audit.period', null);
            }
            $this->assertStringNotContainsString('private-verification-key', $response->getContent());
        }
        Http::assertNothingSent();
    }

    public function test_foreign_or_inconsistent_links_remain_unknown_and_foreign_mail_is_excluded(): void
    {
        $actor = $this->actor();
        $foreign = $this->actor(org: 'FOREIGN');
        $foreignMessage = $this->message($foreign, $foreign);
        $message = $this->message($actor, $actor, ['created_at' => now()->addSecond()]);
        $this->link($message, $this->cycle($foreign));
        $this->actingAs($actor)->getJson('/api/integrations/mail')->assertOk()->assertJsonCount(1, 'data.history')
            ->assertJsonPath('data.history.0.audit.source', 'unknown')->assertJsonPath('data.history.0.audit.period', null)
            ->assertJsonMissing(['id' => $foreignMessage->id]);
        $message->update(['created_by' => $foreign->id]);
        $this->getJson('/api/integrations/mail')->assertOk()->assertJsonPath('data.history.0.audit.created_by_name', null);
        ReportAutomationDelivery::query()->delete();
        $this->link($message, $this->cycle($actor), $foreign->id);
        $this->getJson('/api/integrations/mail')->assertOk()->assertJsonPath('data.history.0.audit.source', 'unknown');
    }

    public function test_history_is_bounded_stably_ordered_and_handles_interrupted_send_without_mutating_it(): void
    {
        $actor = $this->actor();
        $ids = [];
        for ($index = 0; $index < 23; $index++) {
            $ids[] = $this->message($actor, $actor, ['status' => 'sending', 'started_at' => now()->subMinutes(6), 'attempts' => 1])->id;
        }
        rsort($ids, SORT_STRING);
        $response = $this->actingAs($actor)->getJson('/api/integrations/mail')->assertOk()->assertJsonCount(20, 'data.history')
            ->assertJsonPath('data.history.0.status', 'unknown')->assertJsonPath('data.history.0.error_code', 'PROCESS_INTERRUPTED');
        $this->assertSame(array_slice($ids, 0, 20), array_column($response->json('data.history'), 'id'));
        $this->assertSame(23, MailMessage::where('status', 'sending')->count());
        Http::assertNothingSent();
    }

    public function test_history_permissions_are_unchanged_and_optional_feature_tables_are_not_required(): void
    {
        foreach (['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT', 'HR_MANAGER', 'OFFICE_STAFF'] as $role) {
            $actor = $this->actor($role);
            $response = $this->actingAs($actor)->getJson('/api/integrations/mail');
            in_array($role, ['OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT'], true) ? $response->assertOk() : $response->assertForbidden();
        }
        $actor = $this->actor();
        $this->message($actor, $actor);
        Schema::disableForeignKeyConstraints();
        Schema::drop('personal_weekly_mail_deliveries');
        Schema::drop('report_automation_deliveries');
        Schema::drop('report_automation_cycles');
        Schema::enableForeignKeyConstraints();
        $this->actingAs($actor)->getJson('/api/integrations/mail')->assertOk()->assertJsonPath('data.history.0.audit.source', 'unknown');
        Http::assertNothingSent();
    }
}
