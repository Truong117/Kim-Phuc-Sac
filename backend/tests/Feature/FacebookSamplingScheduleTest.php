<?php

namespace Tests\Feature;

use App\Jobs\SendFacebookSamplingAlert;
use App\Jobs\SyncFacebookAnalytics;
use App\Jobs\SyncSocialMetrics;
use App\Models\FacebookAnalyticsState;
use App\Models\IntegrationEntry;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\Social\Analytics\FacebookAnalyticsSync;
use App\Services\Social\Analytics\FacebookSamplingDispatcher;
use App\Services\Social\Analytics\FacebookSamplingPolicy;
use App\Services\Social\FacebookPostTracking;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class FacebookSamplingScheduleTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $admin;

    private IntegrationEntry $entry;

    private SocialConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Ho_Chi_Minh')->utc());
        config(['social_metrics.enabled' => true, 'social_metrics.graph_version' => 'v27.0', 'social_metrics.views_metric' => null,
            'facebook_analytics.enabled' => true, 'facebook_analytics.auto_sample_enabled' => true, 'facebook_analytics.auto_sample_entry_ids' => []]);
        $this->seed(AuthorizationSeeder::class);
        $this->admin = User::factory()->create();
        $member = $this->createMembership($this->admin);
        $this->attachRole($member['membership_id'], $this->createRole('ADMIN'));
        $this->entry = IntegrationEntry::query()->create(['organization_id' => $member['organization_id'], 'kind' => 'social', 'platform' => 'facebook', 'name' => 'KPS', 'url' => 'https://facebook.com/kps', 'url_hash' => hash('sha256', 'schedule'), 'responsible_user_id' => $this->admin->id, 'enabled' => true]);
        $this->connection = SocialConnection::query()->create(['integration_entry_id' => $this->entry->id, 'organization_id' => $this->entry->organization_id, 'page_id' => '100', 'page_name' => 'KPS', 'access_token' => 'private-fixture-token', 'status' => 'connected', 'connected_by' => $this->admin->id, 'revision' => 1]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function at(string $local): string
    {
        return CarbonImmutable::parse($local, 'Asia/Ho_Chi_Minh')->utc()->toDateTimeString();
    }

    private function analyticsPost(int $id, string $published, ?string $sampled = null): int
    {
        $post = DB::table('facebook_analytics_posts')->insertGetId(['social_connection_id' => $this->connection->id, 'organization_id' => $this->entry->organization_id, 'external_id' => '100_'.$id,
            'url' => 'https://facebook.com/kps/posts/'.$id, 'message' => 'Fixture', 'type' => 'post', 'published_at' => $this->at($published), 'created_at' => $this->at($published), 'updated_at' => now(), 'sampled_at' => $sampled === null ? null : $this->at($sampled)]);
        if ($sampled !== null) {
            DB::table('facebook_analytics_samples')->insert(['post_id' => $post, 'definition' => FacebookAnalyticsSync::definition(), 'bucket' => CarbonImmutable::parse($this->at($sampled))->startOfHour(), 'sampled_at' => $this->at($sampled), 'metrics' => '{"likes":1,"comments":0,"media_views":null}']);
        }

        return $post;
    }

    private function state(): FacebookAnalyticsState
    {
        return FacebookAnalyticsState::query()->firstOrCreate(['social_connection_id' => $this->connection->id], ['from_date' => '2026-08-12', 'to_date' => '2026-11-09', 'catalogue_complete' => true, 'catalogued_at' => $this->at('2026-11-09 09:05')]);
    }

    private function runLast(): void
    {
        Queue::pushed(SyncFacebookAnalytics::class)->last()->handle(app(FacebookAnalyticsSync::class));
    }

    private function existingPause(string $code = 'SOCIAL_RATE_LIMITED', int $hoursAgo = 24): FacebookAnalyticsState
    {
        $failed = now()->subHours($hoursAgo);
        $state = $this->state();
        $state->update(['updated_at' => $failed, 'status' => 'failed', 'error_code' => $code,
            'sampling_schedule' => ['binding' => '1:1:'.$this->admin->id, 'paused' => true, 'failures' => 3,
                'retry_after' => $failed->copy()->addHour()->toIso8601String()],
            'sampling_next_check_at' => now()]);

        return $state;
    }

    private function read()
    {
        return $this->actingAs($this->admin)->getJson('/api/social-analytics/facebook/'.$this->entry->id.'?from_date=2026-11-03&to_date=2026-11-09');
    }

    public function test_policy_uses_vietnam_slots_and_age_boundaries(): void
    {
        $policy = app(FacebookSamplingPolicy::class);
        $now = CarbonImmutable::now();
        foreach ([['2026-11-02 01:00', 'young'], ['2026-11-01 23:00', 'daily'], ['2026-10-10 10:00', 'daily'], ['2026-10-09 10:00', 'weekly']] as [$published, $tier]) {
            $this->assertSame($tier, $policy->tier($this->at($published), $now));
        }
        $this->assertSame($this->at('2026-11-09 09:00'), $policy->slots($now)['young']->toDateTimeString());
        $this->assertSame($this->at('2026-11-08 21:00'), $policy->slots($now)['daily']->toDateTimeString());
        $this->assertSame($this->at('2026-11-08 21:00'), $policy->slots($now)['weekly']->toDateTimeString());
        $before = CarbonImmutable::parse('2026-11-08 20:59', 'Asia/Ho_Chi_Minh');
        $this->assertSame($this->at('2026-11-01 21:00'), $policy->slots($before)['weekly']->toDateTimeString());
        $this->assertSame($this->at('2026-11-09 21:00'), $policy->nextCheck($now)->toDateTimeString());
    }

    public function test_due_sampling_prioritizes_young_posts_and_does_not_redownload_a_fresh_catalogue(): void
    {
        $young = $this->analyticsPost(1, '2026-11-08 12:00', '2026-11-09 08:50');
        $this->analyticsPost(2, '2026-10-20 12:00', '2026-11-08 21:05');
        $this->analyticsPost(3, '2026-09-20 12:00', '2026-11-08 21:10');
        $this->state()->update(['sampling_schedule' => ['binding' => '1:1:'.$this->admin->id, 'activated_at' => $this->at('2026-11-08 00:00')]]);
        Http::fake(['*' => Http::response(['summary' => ['total_count' => 5]])]);
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(1, $dispatcher->dispatch());
        $this->assertSame(0, $dispatcher->dispatch());
        Http::assertNothingSent();
        $this->runLast();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'published_posts'));
        $this->assertDatabaseCount('facebook_analytics_samples', 4);
        $this->assertDatabaseHas('facebook_analytics_samples', ['post_id' => $young, 'scheduled_for' => $this->at('2026-11-09 09:00'), 'sampled_at' => $this->at('2026-11-09 10:00'), 'sampling_late' => true]);
        Queue::assertPushed(SyncFacebookAnalytics::class, 1);
        $this->read()->assertOk()->assertJsonPath('data.sampling.due_posts', 0)->assertJsonPath('data.sampling.late_posts', 1)->assertJsonPath('data.sampling.next_check_at', '2026-11-09T14:00:00+00:00')->assertDontSee('private-fixture-token');
    }

    public function test_bootstrap_samples_have_actual_time_and_no_invented_history(): void
    {
        $this->analyticsPost(1, '2026-11-08 12:00');
        $this->analyticsPost(2, '2026-09-20 12:00');
        $this->state();
        Http::fake(['*' => Http::response(['summary' => ['total_count' => 5]])]);
        app(FacebookSamplingDispatcher::class)->dispatch();
        $this->runLast();
        $this->assertDatabaseCount('facebook_analytics_samples', 2);
        $this->assertSame(2, DB::table('facebook_analytics_samples')->where('sampled_at', now())->where('sampling_late', false)->where('scheduled_for', now())->count());
        $this->read()->assertOk()->assertJsonPath('data.sampling.never_sampled_posts', 0)->assertJsonPath('data.sampling.late_posts', 0);
    }

    public function test_sleep_resume_collects_one_current_observation_instead_of_filling_missed_slots(): void
    {
        $this->analyticsPost(1, '2026-11-08 12:00', '2026-11-09 09:05');
        $state = $this->state();
        $state->update(['sampling_schedule' => ['binding' => '1:1:'.$this->admin->id, 'activated_at' => $this->at('2026-11-08 00:00')], 'sampling_next_check_at' => now()->subDay()]);
        Http::fake(function ($r) {
            return str_contains($r->url(), 'published_posts') ? Http::response(['data' => []]) : Http::response(['summary' => ['total_count' => 9]]);
        });
        $this->travelTo(CarbonImmutable::parse('2026-11-11 10:00', 'Asia/Ho_Chi_Minh')->utc());
        app(FacebookSamplingDispatcher::class)->dispatch();
        $this->runLast();
        $this->assertDatabaseCount('facebook_analytics_samples', 2);
        $this->assertDatabaseHas('facebook_analytics_samples', ['sampled_at' => $this->at('2026-11-11 10:00'), 'scheduled_for' => $this->at('2026-11-11 09:00'), 'sampling_late' => true]);
    }

    public function test_transient_failures_back_off_then_pause_and_manual_success_resumes_sampling(): void
    {
        $limited = true;
        Http::fake(function () use (&$limited) {
            return $limited ? Http::response(['error' => ['code' => 4]], 429) : Http::response(['data' => []]);
        });
        $dispatcher = app(FacebookSamplingDispatcher::class);
        for ($i = 1; $i <= 3; $i++) {
            $this->assertSame(1, $dispatcher->dispatch());
            $this->runLast();
            $this->assertSame($i, FacebookAnalyticsState::query()->firstOrFail()->sampling_schedule['failures']);
            $this->assertSame(0, $dispatcher->dispatch());
            $this->travel(61)->minutes();
        }
        $this->assertSame(0, $dispatcher->dispatch());
        $this->read()->assertOk()->assertJsonPath('data.sampling.status', 'paused');
        $limited = false;
        $this->assertTrue(app(FacebookAnalyticsSync::class)->enqueue($this->entry->id, $this->admin->id));
        $this->runLast();
        $this->assertFalse(FacebookAnalyticsState::query()->firstOrFail()->sampling_schedule['paused']);
    }

    public function test_dispatcher_bookkeeping_does_not_keep_a_dead_queue_heartbeat_alive(): void
    {
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $dispatcher->dispatch();
        $at = FacebookAnalyticsState::query()->firstOrFail()->updated_at->toIso8601String();
        $this->travel(5)->minutes();
        $dispatcher->dispatch();
        $this->assertSame($at, FacebookAnalyticsState::query()->firstOrFail()->updated_at->toIso8601String());
        $this->travel(5)->minutes();
        $dispatcher->dispatch();
        $this->assertDatabaseHas('facebook_analytics_states', ['status' => 'failed', 'error_code' => 'FACEBOOK_ANALYTICS_JOB_FAILED']);
        $this->assertSame(1, FacebookAnalyticsState::query()->firstOrFail()->sampling_schedule['failures']);
        Http::assertNothingSent();
    }

    public function test_staggered_starts_survive_a_sleeping_worker_and_never_delay_manual_sync(): void
    {
        for ($id = 101; $id <= 105; $id++) {
            $entry = $this->entry->replicate();
            $entry->url_hash = hash('sha256', 'page-'.$id);
            $entry->save();
            $this->connection->replicate()->fill(['integration_entry_id' => $entry->id, 'page_id' => (string) $id])->save();
        }
        Http::fake(['*' => Http::response(['data' => []])]);
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(5, $dispatcher->dispatch());
        $jobs = Queue::pushed(SyncFacebookAnalytics::class)->values();
        $this->assertNull($jobs[0]->delay);
        foreach ([1, 2, 3, 4] as $index) {
            $this->assertTrue($jobs[$index]->delay->eq(now()->addMinutes($index)));
        }
        $this->travel(4)->minutes();
        $sync = app(FacebookAnalyticsSync::class);
        $jobs[0]->handle($sync);
        $jobs[1]->handle($sync);
        Http::assertSentCount(1);
        $deferred = Queue::pushed(SyncFacebookAnalytics::class)->last();
        $this->assertSame($jobs[1]->runId, $deferred->runId);
        $this->assertTrue($deferred->delay->eq(now()->addMinute()));
        $this->assertTrue($sync->enqueue($this->entry->id, $this->admin->id));
        $this->assertNull(Queue::pushed(SyncFacebookAnalytics::class)->last()->delay);
        $this->runLast();
        Http::assertSentCount(2);
        $this->travel(1)->minute();
        $deferred->handle($sync);
        Http::assertSentCount(3);
        $this->assertSame(1, $dispatcher->dispatch());
    }

    public function test_legacy_rate_limit_recovers_with_a_real_scheduled_cycle_and_clears_incident_only_on_success(): void
    {
        $state = $this->existingPause();
        $dispatcher = app(FacebookSamplingDispatcher::class);
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->assertSame(1, $dispatcher->dispatch());
        $this->assertSame(0, $dispatcher->dispatch());
        $this->assertSame('scheduled', $state->refresh()->counts['mode']);
        $this->assertTrue($state->sampling_schedule['paused']);
        $this->assertSame(0, $state->sampling_schedule['recovery_attempts']);
        $this->read()->assertOk()->assertJsonPath('data.sampling.status', 'queued')
            ->assertJsonPath('data.sampling.error_code', null)->assertDontSee($state->sampling_schedule['pause_id']);
        $this->runLast();
        Http::assertSentCount(1);
        $this->assertFalse($state->refresh()->sampling_schedule['paused']);
        $this->assertArrayNotHasKey('pause_id', $state->sampling_schedule);
        $this->assertSame(0, $state->sampling_schedule['failures']);
        $this->assertDatabaseCount('facebook_analytics_samples', 0);
        $this->assertSame(0, $dispatcher->dispatch());
    }

    public function test_rate_limit_backoff_allows_two_spaced_recoveries_without_alert_spam_or_manual_bypass(): void
    {
        config(['kps_mail.enabled' => true, 'kps_mail.send_enabled' => true, 'kps_mail.test_recipients' => ['admin@kps.vn']]);
        $dispatcher = app(FacebookSamplingDispatcher::class);
        Http::fake(['*' => Http::response(['error' => ['code' => 4]], 429)]);
        for ($i = 1; $i <= 3; $i++) {
            if ($i > 1) {
                $this->travel(1)->hour();
            }
            $this->assertSame(1, $dispatcher->dispatch());
            $this->runLast();
        }
        $this->read()->assertOk()->assertJsonPath('data.sampling.status', 'paused')
            ->assertJsonPath('data.sampling.recovery_at', now()->addHours(6)->toIso8601String())
            ->assertJsonPath('data.sampling.retry_after', now()->addHour()->toIso8601String())
            ->assertJsonPath('data.sampling.recovery_attempts', 0)->assertJsonPath('data.sampling.recovery_limit', 2);
        $manual = '/api/social-analytics/facebook/'.$this->entry->id.'/sync';
        $this->postJson($manual)->assertConflict();
        foreach ([1 => 6, 2 => 12] as $attempt => $hours) {
            $this->travel($hours * 60 - 1)->minutes();
            $this->assertSame(0, $dispatcher->dispatch());
            $this->travel(1)->minute();
            $this->assertSame(1, $dispatcher->dispatch());
            $this->runLast();
            $this->assertSame($attempt, $this->state()->sampling_schedule['recovery_attempts']);
        }
        $this->travel(2)->days();
        $this->assertSame(0, $dispatcher->dispatch());
        $this->read()->assertJsonPath('data.sampling.status', 'paused')
            ->assertJsonPath('data.sampling.recovery_at', null)->assertJsonPath('data.sampling.retry_after', null);
        $this->postJson($manual)->assertAccepted();
        $this->runLast();
        $this->postJson($manual)->assertConflict();
        $this->travel(24)->hours();
        $this->assertSame(0, $dispatcher->dispatch());
        Queue::assertPushed(SendFacebookSamplingAlert::class, 1);
        Http::assertSentCount(6);
    }

    public function test_a_recovery_with_multiple_batches_consumes_one_attempt_and_waits_for_the_final_result(): void
    {
        config(['facebook_analytics.samples_per_job' => 1]);
        $state = $this->existingPause();
        $this->analyticsPost(1, '2026-11-08 08:00');
        $this->analyticsPost(2, '2026-11-08 09:00');
        Http::fake(fn ($r) => str_contains($r->url(), 'published_posts')
            ? Http::response(['data' => []]) : Http::response(['summary' => ['total_count' => 5]]));
        app(FacebookSamplingDispatcher::class)->dispatch();
        $this->runLast();
        $this->assertSame('queued', $state->refresh()->status);
        $this->assertTrue($state->sampling_schedule['paused']);
        $this->assertSame(1, $state->sampling_schedule['recovery_attempts']);
        $this->assertDatabaseCount('facebook_analytics_samples', 1);
        $this->travel(5)->seconds();
        $this->runLast();
        $this->assertSame('idle', $state->refresh()->status);
        $this->assertFalse($state->sampling_schedule['paused']);
        $this->assertDatabaseCount('facebook_analytics_samples', 2);
        Queue::assertPushed(SyncFacebookAnalytics::class, 2);
    }

    public function test_old_pauses_obey_remaining_delay_and_an_access_error_ends_automatic_recovery(): void
    {
        $state = $this->existingPause(hoursAgo: 2);
        $dispatcher = app(FacebookSamplingDispatcher::class);
        Http::fake(['*' => Http::response(['error' => ['code' => 10]], 403)]);
        $this->assertSame(0, $dispatcher->dispatch());
        $this->assertTrue($state->refresh()->sampling_next_check_at->eq(now()->addHours(4)));
        $this->travel(4)->hours();
        $this->assertSame(1, $dispatcher->dispatch());
        $this->runLast();
        $this->assertNull($state->refresh()->sampling_schedule['recovery_at']);
        $this->assertSame('SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE', $state->error_code);
        $this->travel(1)->day();
        $this->assertSame(0, $dispatcher->dispatch());
        Http::assertSentCount(1);
    }

    public function test_disabling_before_a_recovery_starts_consumes_no_attempt_and_does_not_strand_the_page(): void
    {
        $state = $this->existingPause();
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(1, $dispatcher->dispatch());
        config(['facebook_analytics.auto_sample_enabled' => false]);
        $this->runLast();
        Http::assertNothingSent();
        $this->assertSame(0, $state->refresh()->sampling_schedule['recovery_attempts']);
        config(['facebook_analytics.auto_sample_enabled' => true]);
        $this->travel(15)->minutes();
        $this->assertSame(1, $dispatcher->dispatch());
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->runLast();
        $this->assertFalse($state->refresh()->sampling_schedule['paused']);
        Http::assertSentCount(1);
    }

    public function test_dispatcher_does_not_put_a_correlated_subquery_in_the_order_by_on_tidb(): void
    {
        // SQLite accepts ORDER BY EXISTS referencing the outer alias; TiDB rejects it with 1054.
        $dispatcher = app(FacebookSamplingDispatcher::class);
        foreach ([true, false] as $enabled) {
            config(['facebook_analytics.milestones_enabled' => $enabled]);
            $queries = DB::pretend(fn () => $dispatcher->dispatch());
            $this->assertCount(1, $queries);
            $sql = strtolower(str_replace(['"', '`'], '', $queries[0]['query']));
            $this->assertStringNotContainsString('order by exists', $sql);
            if ($enabled) {
                $this->assertStringContainsString('as milestone_due', $sql);
                $this->assertStringContainsString('order by milestone_due desc, s.sampling_next_check_at asc, c.id asc', $sql);
            } else {
                $this->assertStringNotContainsString('milestone_due', $sql);
                $this->assertStringContainsString('order by s.sampling_next_check_at asc, c.id asc', $sql);
            }
        }
    }

    public function test_urgent_milestone_goes_before_an_ordinary_catalogue_even_if_its_next_check_is_later(): void
    {
        config(['facebook_analytics.milestones_enabled' => true]);
        $this->analyticsPost(1, '2026-11-08 09:34', '2026-11-09 09:10');
        $this->state()->update(['sampling_next_check_at' => now()->addHours(2)]);
        $entry = $this->entry->replicate();
        $entry->url_hash = hash('sha256', 'later');
        $entry->save();
        $this->connection->replicate()->fill(['integration_entry_id' => $entry->id, 'page_id' => '104'])->save();
        $this->assertSame(2, app(FacebookSamplingDispatcher::class)->dispatch());
        $first = Queue::pushed(SyncFacebookAnalytics::class)->first();
        $this->assertSame($this->entry->id, $first->entryId);
        $this->assertNull($first->delay);
    }

    public function test_legacy_permission_pause_is_not_probed_and_a_dead_recovery_is_fenced(): void
    {
        $state = $this->existingPause('SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE');
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(0, $dispatcher->dispatch());
        $this->travel(1)->day();
        $this->assertSame(0, $dispatcher->dispatch());
        $this->existingPause();
        $this->assertSame(1, $dispatcher->dispatch());
        $this->travel(10)->minutes();
        $this->assertSame(0, $dispatcher->dispatch());
        $this->assertSame('FACEBOOK_ANALYTICS_JOB_FAILED', $state->refresh()->error_code);
        $this->assertTrue($state->sampling_schedule['paused']);
        $this->runLast();
        Http::assertNothingSent();
    }

    public function test_pilot_scope_and_disabled_feature_make_no_provider_calls(): void
    {
        config(['facebook_analytics.auto_sample_entry_ids' => [$this->entry->id + 1]]);
        $this->assertSame(0, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->read()->assertJsonPath('data.sampling.status', 'off');
        config(['facebook_analytics.auto_sample_entry_ids' => []]);
        app(FacebookSamplingDispatcher::class)->dispatch();
        config(['facebook_analytics.auto_sample_enabled' => false]);
        $this->runLast();
        $this->assertDatabaseHas('facebook_analytics_states', ['status' => 'failed', 'error_code' => 'FACEBOOK_ANALYTICS_SCHEDULE_DISABLED']);
        Http::assertNothingSent();
    }

    public function test_disabled_sampling_does_not_require_new_columns_and_migration_preserves_old_samples(): void
    {
        $this->analyticsPost(1, '2026-11-08 12:00', '2026-11-09 09:05');
        $migration = require database_path('migrations/2026_11_09_000000_add_facebook_sampling_schedule.php');
        $migration->down();
        config(['facebook_analytics.auto_sample_enabled' => false]);
        $this->assertSame(0, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->read()->assertOk()->assertJsonPath('data.sampling.enabled', false);
        $migration->up();
        $this->assertDatabaseCount('facebook_analytics_samples', 1);
        $this->assertDatabaseHas('facebook_analytics_samples', ['scheduled_for' => null, 'sampling_late' => null]);
    }

    public function test_old_hourly_dispatch_does_not_bypass_age_cadences_when_auto_sampling_is_enabled(): void
    {
        $this->artisan('social-metrics:dispatch')->assertSuccessful();
        Queue::assertPushed(SyncSocialMetrics::class, 1);
        Queue::assertNotPushed(SyncFacebookAnalytics::class);
        $this->artisan('facebook-analytics:dispatch')->assertSuccessful();
        Queue::assertPushed(SyncFacebookAnalytics::class, 1);
        Http::assertNothingSent();
    }

    public function test_a_cycle_crossing_the_next_slot_does_not_skip_that_due_check(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 20:59', 'Asia/Ho_Chi_Minh')->utc());
        $this->analyticsPost(1, '2026-11-08 12:00');
        $this->state();
        Http::fake(function ($r) {
            $this->travelTo(CarbonImmutable::parse('2026-11-09 21:03', 'Asia/Ho_Chi_Minh')->utc());

            return str_contains($r->url(), 'published_posts') ? Http::response(['data' => []]) : Http::response(['summary' => ['total_count' => 5]]);
        });
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(1, $dispatcher->dispatch());
        $this->runLast();
        $this->assertTrue(FacebookAnalyticsState::query()->firstOrFail()->sampling_next_check_at->lte(now()));
        $this->assertSame(1, $dispatcher->dispatch()); // Discover posts published since the morning catalogue.
    }

    public function test_permission_errors_pause_instead_of_repeated_provider_calls(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 10]], 403)]);
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(1, $dispatcher->dispatch());
        $this->runLast();
        $this->assertTrue(FacebookAnalyticsState::query()->firstOrFail()->sampling_schedule['paused']);
        $this->travel(2)->hours();
        $this->assertSame(0, $dispatcher->dispatch());
        Http::assertSentCount(1);
    }

    public function test_disabling_the_schedule_during_provider_io_fences_sample_writes(): void
    {
        $this->analyticsPost(1, '2026-11-08 12:00');
        $this->state();
        Http::fake(function () {
            config(['facebook_analytics.auto_sample_enabled' => false]);

            return Http::response(['summary' => ['total_count' => 5]]);
        });
        app(FacebookSamplingDispatcher::class)->dispatch();
        $this->runLast();
        $this->assertDatabaseCount('facebook_analytics_samples', 0);
        $this->assertDatabaseHas('facebook_analytics_states', ['error_code' => 'FACEBOOK_ANALYTICS_SCHEDULE_DISABLED']);
    }

    public function test_health_waits_between_planned_checks_and_flags_only_a_missed_deadline(): void
    {
        $this->analyticsPost(1, '2026-11-08 12:00', '2026-11-09 09:05');
        $this->state()->update(['sampling_schedule' => ['last_checked_at' => $this->at('2026-11-09 09:00')], 'sampling_next_check_at' => $this->at('2026-11-09 21:00')]);
        $this->read()->assertOk()->assertJsonPath('data.sampling.status', 'waiting');
        $this->travelTo(CarbonImmutable::parse('2026-11-09 21:15', 'Asia/Ho_Chi_Minh')->utc());
        $this->read()->assertOk()->assertJsonPath('data.sampling.status', 'unconfirmed');
    }

    public function test_sampling_window_uses_the_frozen_anchor_when_old_discovery_dates_are_reused(): void
    {
        $this->analyticsPost(1, '2026-11-09 08:00');
        $this->state()->update(['from_date' => '2026-08-11', 'to_date' => '2026-11-08']);
        Http::fake(['*' => Http::response(['summary' => ['total_count' => 5]])]);
        app(FacebookSamplingDispatcher::class)->dispatch();
        $this->runLast();
        $this->assertDatabaseCount('facebook_analytics_samples', 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'published_posts'));
    }

    public function test_revoked_principal_is_not_queued_and_the_page_explains_its_blocked_state(): void
    {
        DB::table('organization_memberships')->where('user_id', $this->admin->id)->update(['is_active' => false]);
        $this->assertSame(0, app(FacebookSamplingDispatcher::class)->dispatch());
        Queue::assertNotPushed(SyncFacebookAnalytics::class);
        $this->assertNotNull(FacebookAnalyticsState::query()->firstOrFail()->sampling_next_check_at);
        Http::assertNothingSent();
    }

    public function test_unavailable_age_due_post_does_not_pause_other_samples_or_create_a_fake_milestone(): void
    {
        config(['facebook_analytics.milestones_enabled' => true]);
        $unavailable = $this->analyticsPost(1, '2026-11-08 10:00');
        $healthy = $this->analyticsPost(2, '2026-11-08 09:55');
        $this->state();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'published_posts')) {
                return Http::response(['data' => [['id' => '100_2']]]);
            }
            if (str_contains($request->url(), '/100_1/reactions')) {
                return Http::response(['error' => ['code' => 100, 'error_subcode' => 33]], 400);
            }

            return Http::response(['summary' => ['total_count' => 5]]);
        });
        $this->assertSame(1, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->runLast();
        $state = FacebookAnalyticsState::query()->firstOrFail();
        $this->assertSame('idle', $state->status);
        $this->assertSame(1, $state->counts['skipped_posts']);
        $this->assertSame(1, $state->counts['ready_posts']);
        $this->assertFalse($state->sampling_schedule['paused']);
        $this->assertDatabaseMissing('facebook_analytics_samples', ['post_id' => $unavailable]);
        $this->assertDatabaseMissing('facebook_analytics_milestones', ['post_id' => $unavailable]);
        $this->assertDatabaseHas('facebook_analytics_samples', ['post_id' => $healthy]);
        $this->assertDatabaseHas('facebook_analytics_milestones', ['post_id' => $healthy]);
    }

    public function test_repeated_isolated_failure_defers_only_that_post_then_recovers_at_retry_time(): void
    {
        $missingId = $this->analyticsPost(1, '2026-11-08 09:55');
        $this->analyticsPost(2, '2026-11-08 10:00');
        $this->state();
        $missingCalls = 0;
        $available = false;
        Http::fake(function ($r) use (&$available, &$missingCalls) {
            if (str_contains($r->url(), 'published_posts')) {
                return Http::response(['data' => [['id' => '100_2']]]);
            }
            if (str_contains($r->url(), '/100_1/reactions')) {
                $missingCalls++;
                if (! $available) {
                    return Http::response(['error' => ['code' => 100, 'error_subcode' => 33]], 400);
                }
            }

            return Http::response(['summary' => ['total_count' => 5]]);
        });
        $sync = app(FacebookAnalyticsSync::class);
        $this->assertSame(1, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->runLast();
        $sync->enqueue($this->entry->id, $this->admin->id);
        $this->runLast();
        $retry = now()->addDay();
        $this->assertDatabaseHas('facebook_post_tracking', ['external_id' => '100_1', 'failure_count' => 2, 'retry_at' => $retry]);
        $sync->enqueue($this->entry->id, $this->admin->id);
        $this->runLast();
        $this->assertSame(2, $missingCalls);
        $this->assertSame(1, $this->state()->counts['ready_posts']);
        $this->assertSame(1, $this->state()->counts['deferred_posts']);
        $this->read()->assertOk()->assertJsonPath('data.sampling.deferred_posts', 1)->assertJsonPath('data.sampling.overdue_posts', 0);
        $this->assertDatabaseMissing('facebook_analytics_samples', ['post_id' => $missingId]);

        // The morning catalogue check encounters the existing cooldown; it schedules
        // another check at expiry even though the next normal check is in the evening.
        $this->travelTo($retry->copy()->subHour());
        $this->assertSame(1, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->runLast();
        $this->assertSame(2, $missingCalls);
        $this->assertTrue($this->state()->sampling_next_check_at->eq($retry));
        $this->travelTo($retry);
        $available = true;
        $this->assertSame(1, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->runLast();
        $this->assertSame(3, $missingCalls);
        $this->assertDatabaseHas('facebook_post_tracking', ['external_id' => '100_1', 'failure_count' => 0, 'retry_at' => null]);
        $this->assertDatabaseHas('facebook_analytics_samples', ['post_id' => $missingId, 'sampled_at' => now(), 'scheduled_for' => $retry, 'sampling_late' => false]);
        $this->assertSame(2, $this->state()->counts['ready_posts']);

        $this->travelTo(CarbonImmutable::parse('2026-11-10 21:00', 'Asia/Ho_Chi_Minh')->utc());
        $this->assertSame(1, app(FacebookSamplingDispatcher::class)->dispatch());
        $this->runLast();
        $this->assertSame(4, $missingCalls);
        $this->assertDatabaseHas('facebook_analytics_samples', ['post_id' => $missingId, 'scheduled_for' => now(), 'sampling_late' => false]);
    }

    public function test_stop_during_provider_io_preserves_history_and_excludes_even_urgent_age_checks(): void
    {
        config(['facebook_analytics.milestones_enabled' => true]);
        $post = $this->analyticsPost(1, '2026-11-08 10:00', '2026-11-08 10:01');
        $this->analyticsPost(2, '2026-10-20 12:00', '2026-11-08 21:05');
        $this->state();
        Http::fake(function ($r) {
            if (str_contains($r->url(), '/100_1/comments')) {
                app(FacebookPostTracking::class)->setStopped($this->connection, '100_1', true, $this->admin->id);
            }

            return Http::response(['summary' => ['total_count' => 5]]);
        });
        $dispatcher = app(FacebookSamplingDispatcher::class);
        $this->assertSame(1, $dispatcher->dispatch());
        $this->runLast();
        $this->assertSame('idle', $this->state()->status);
        $this->assertSame(1, $this->state()->counts['catalogue_posts']);
        $this->assertSame(1, $this->state()->counts['ready_posts']);
        $this->assertSame(1, $this->state()->counts['stopped_posts']);
        $this->assertDatabaseCount('facebook_analytics_samples', 2);
        $this->assertDatabaseMissing('facebook_analytics_milestones', ['post_id' => $post]);
        $this->read()->assertOk()->assertJsonPath('data.sampling.total_posts', 1)->assertJsonPath('data.sampling.overdue_posts', 0)
            ->assertJsonPath('data.sampling.stopped_posts', 1);
        $this->assertSame(0, $dispatcher->dispatch());
        Http::assertSentCount(2);
    }
}
