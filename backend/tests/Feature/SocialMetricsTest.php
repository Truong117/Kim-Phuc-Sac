<?php

namespace Tests\Feature;

use App\Jobs\SyncSocialMetrics;
use App\Models\DailyReport;
use App\Models\DailyReportItem;
use App\Models\IntegrationEntry;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\AI\WorkReportAnalysisService;
use App\Services\AI\WorkReportSnapshot;
use App\Services\Social\FacebookPostTracking;
use App\Services\Social\FacebookReference;
use App\Services\Social\ReportLinkCheck;
use App\Services\Social\SocialMetricsRead;
use App\Services\Social\SocialMetricsSync;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class SocialMetricsTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $admin;

    private IntegrationEntry $entry;

    private string $shareTarget = 'https://facebook.com/reel/555';

    private bool $providerFailure = false;

    private bool $numericAliasMode = false;

    private int $likes = 10;

    private ?int $views = 100;

    private string $interrupt = '';

    private string $token = 'test-only-not-a-real-token-123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 5)->setTime(3, 0));
        config(['social_metrics.enabled' => true, 'social_metrics.graph_version' => 'v26.0', 'social_metrics.views_metric' => 'post_media_view', 'work_report_ai.use_daily_documents' => false]);
        $this->seed(AuthorizationSeeder::class);
        $this->admin = $this->actor('ADMIN');
        $organization = DB::table('organizations')->where('code', 'KPS')->value('id');
        $this->entry = IntegrationEntry::query()->create(['organization_id' => $organization, 'kind' => 'social', 'platform' => 'facebook', 'name' => 'KPS test', 'url' => 'https://facebook.com/kps', 'url_hash' => hash('sha256', 'kps'), 'responsible_user_id' => $this->admin->id, 'note' => '', 'enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/share/')) {
                return Http::response('', 302, ['Location' => $this->shareTarget]);
            }
            if ($this->providerFailure) {
                return Http::response(['error' => ['code' => 190, 'message' => 'raw-provider-secret']], 400);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($this->numericAliasMode && $path === '/987/posts/555') {
                return Http::response('', 302, ['Location' => 'https://facebook.com/official/posts/pfbidExample']);
            }
            if ($path === '/v26.0/100/published_posts' && $this->interrupt === 'disconnect') {
                $row = SocialConnection::query()->first();
                $row->update(['status' => 'disconnected', 'access_token' => null, 'revision' => $row->revision + 1, 'lease_token' => null, 'leased_until' => null]);
            }
            if ($path === '/v26.0/100/published_posts' && $this->interrupt === 'revoke') {
                DB::table('organization_memberships')->where('user_id', $this->admin->id)->update(['is_active' => false]);
            }
            if ($path === '/v26.0/100_555/comments' && $this->interrupt === 'stop_then_resume') {
                $connection = SocialConnection::query()->firstOrFail();
                $tracking = app(FacebookPostTracking::class);
                $tracking->setStopped($connection, '100_555', true, $this->admin->id);
                $tracking->setStopped($connection, '100_555', false, $this->admin->id);
            }

            return match ($path) {
                '/v26.0/me' => Http::response(['id' => '100', 'name' => 'KPS Page', 'category' => 'Test Page']),
                '/v26.0/100/published_posts' => Http::response(['data' => [['id' => '100_555', 'permalink_url' => $this->numericAliasMode ? 'https://facebook.com/987/posts/555' : 'https://facebook.com/kps/posts/555', 'from' => ['id' => '100']]]]),
                '/v26.0/100_555/reactions' => Http::response(['data' => [], 'summary' => ['total_count' => $this->likes]]),
                '/v26.0/100_555/comments' => Http::response(['data' => [], 'summary' => ['total_count' => 2]]),
                '/v26.0/100_555/insights' => $this->views === null ? Http::response(['error' => ['code' => 100]], 400) : Http::response(['data' => [['name' => 'post_media_view', 'period' => 'lifetime', 'values' => [['value' => $this->views]]]]]),
                default => Http::response(['error' => ['code' => 100]], 400),
            };
        });
    }

    private function actor(string $role): User
    {
        $user = User::factory()->create();
        $membership = $this->createMembership($user);
        $this->attachRole($membership['membership_id'], $this->createRole($role));

        return $user;
    }

    private function item(User $user, ?string $url = null): DailyReportItem
    {
        $report = DailyReport::query()->create(['organization_id' => $this->entry->organization_id, 'user_id' => $user->id, 'report_date' => now('Asia/Ho_Chi_Minh')->toDateString(), 'locked_at' => now()->subMinute(), 'next_day_plan' => 'Kế hoạch']);

        return $report->items()->create(['content' => 'Bài Facebook', 'result' => 'Đã đăng', 'status' => 'COMPLETED', 'note' => '', 'evidence_links' => [$url ?? 'https://www.facebook.com/kps/posts/555?utm_source=test'], 'sort_order' => 0]);
    }

    private function connect(): void
    {
        $this->actingAs($this->admin)->postJson('/api/integrations/'.$this->entry->id.'/social/connect', ['page_id' => '100', 'access_token' => $this->token])->assertOk()->assertDontSee($this->token);
    }

    public function test_connection_is_verified_encrypted_write_only_and_queue_payload_contains_only_id(): void
    {
        $this->connect();
        $raw = DB::table('social_connections')->value('access_token');
        $this->assertNotSame($this->token, $raw);
        $this->assertStringNotContainsString($this->token, $raw);
        $this->assertSame($this->token, SocialConnection::query()->first()->access_token);
        $this->assertArrayNotHasKey('access_token', SocialConnection::query()->first()->toArray());
        $this->getJson('/api/integrations/'.$this->entry->id.'/social')->assertOk()->assertDontSee($this->token);
        $this->assertGreaterThan(360, config('queue.connections.social_metrics.retry_after'));
        Queue::fake();
        $this->postJson('/api/integrations/'.$this->entry->id.'/social/sync')->assertAccepted();
        Queue::assertPushed(SyncSocialMetrics::class, fn ($job) => $job->entryId === $this->entry->id && $job->queue === 'social-metrics' && $job->connection === 'social_metrics');
    }

    public function test_report_links_deduplicate_posts_and_snapshots_and_compute_observed_growth(): void
    {
        $this->connect();
        $one = $this->item($this->admin);
        $employee = $this->actor('OFFICE_STAFF');
        $two = $this->item($employee, 'https://facebook.com/kps/posts/555');
        app(SocialMetricsSync::class)->run($this->entry->id);
        app(SocialMetricsSync::class)->run($this->entry->id);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/100_555/reactions') && $request['type'] === 'LIKE');
        $this->assertDatabaseCount('social_posts', 1);
        $this->assertDatabaseCount('social_post_sources', 2);
        $this->assertDatabaseCount('social_metric_snapshots', 1);
        $rows = app(SocialMetricsRead::class)->forItems(collect([$one, $two]), '2026-11-05', '2026-11-05');
        $this->assertNull($rows[0]['observed_delta']['likes']);
        $this->travel(1)->hours();
        $this->likes = 15;
        $this->views = 160;
        app(SocialMetricsSync::class)->run($this->entry->id);
        $rows = app(SocialMetricsRead::class)->forItems(collect([$one, $two]), '2026-11-05', '2026-11-05');
        $this->assertCount(1, $rows);
        $this->assertSame(5, $rows[0]['observed_delta']['likes']);
        $this->assertSame(60, $rows[0]['observed_delta']['media_views']);
        $this->assertSame('observed_interval_only', $rows[0]['coverage']);
        $this->assertCount(2, $rows[0]['report_ids']);
        $one->update(['evidence_links' => []]);
        $this->assertSame([], app(SocialMetricsRead::class)->forItems(collect([$one]), '2026-11-05', '2026-11-05'));
    }

    public function test_missing_metric_stays_null_negative_changes_are_not_clamped_and_ai_has_no_external_text(): void
    {
        $this->connect();
        $item = $this->item($this->admin);
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->travel(1)->hours();
        $this->likes = 3;
        $this->views = null;
        app(SocialMetricsSync::class)->run($this->entry->id);
        $capture = app(WorkReportSnapshot::class)->capture($this->admin, '2026-11-05', 7, null);
        $row = $capture['snapshot']['social_metrics'][0];
        $this->assertSame(-7, $row['observed_delta']['likes']);
        $this->assertNull($row['current']['media_views']);
        $this->assertNull($row['observed_delta']['media_views']);
        $this->assertArrayNotHasKey('url', $row);
        $this->assertArrayNotHasKey('channel_name', $row);
        $this->assertStringNotContainsString($this->token, json_encode($capture));
        $this->assertSame([$item->id], $row['item_ids']);
        $analysis = app(WorkReportAnalysisService::class);
        $inputs = $analysis->inputsFor($capture['snapshot'], $analysis->settings());
        $this->assertSame(-7, $inputs[0]['social_metrics'][0]['observed_delta']['likes']);
        $this->assertStringContainsString('Deduplicate post_id', $inputs[0]['social_metrics_policy']);
    }

    public function test_viewers_only_receive_their_current_report_scope_and_cannot_manage_connections(): void
    {
        $this->connect();
        $this->item($this->admin);
        $staff = $this->actor('OFFICE_STAFF');
        $item = $this->item($staff);
        $role = DB::table('roles')->where('code', 'OFFICE_STAFF')->value('id');
        $this->grantPermission($role, $this->createPermission('integrations.view'), null);
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->actingAs($staff)->getJson('/api/integrations/'.$this->entry->id.'/social')->assertOk()->assertJsonPath('data.posts.0.item_ids', [$item->id])->assertJsonPath('data.posts.0.report_ids', [$item->daily_report_id]);
        $this->postJson('/api/integrations/'.$this->entry->id.'/social/connect', ['page_id' => '100', 'access_token' => $this->token])->assertForbidden();
        $this->postJson('/api/integrations/'.$this->entry->id.'/social/sync')->assertForbidden();
    }

    public function test_disabled_feature_and_disconnected_entries_do_not_fetch_or_write(): void
    {
        config(['social_metrics.enabled' => false]);
        app(SocialMetricsSync::class)->run($this->entry->id);
        Http::assertNothingSent();
        config(['social_metrics.enabled' => true]);
        $this->connect();
        $this->item($this->admin);
        $this->deleteJson('/api/integrations/'.$this->entry->id.'/social/connect')->assertNoContent();
        $this->assertNull(SocialConnection::query()->first()->access_token);
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 0);
        $this->assertDatabaseCount('social_metric_snapshots', 0);
    }

    public function test_disconnection_during_network_io_fences_the_old_worker(): void
    {
        $this->connect();
        $this->item($this->admin);
        $this->interrupt = 'disconnect';
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 0);
        $this->assertDatabaseCount('social_metric_snapshots', 0);
        $this->assertSame('disconnected', SocialConnection::query()->first()->status);
        $this->assertNull(SocialConnection::query()->first()->access_token);
    }

    public function test_principal_revocation_during_network_io_prevents_persisting_data(): void
    {
        $this->connect();
        $this->item($this->admin);
        $this->interrupt = 'revoke';
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 0);
        $this->assertDatabaseCount('social_metric_snapshots', 0);
        $this->assertSame('SOCIAL_PRINCIPAL_UNAVAILABLE', SocialConnection::query()->first()->error_code);
    }

    public function test_wrong_page_and_untrusted_link_hosts_never_become_trusted_posts(): void
    {
        $this->actingAs($this->admin)->postJson('/api/integrations/'.$this->entry->id.'/social/connect', ['page_id' => '999', 'access_token' => $this->token])->assertUnprocessable();
        $this->assertDatabaseCount('social_connections', 0);
        foreach (['https://facebook.com.evil.test/kps/posts/555', 'http://facebook.com/kps/posts/555', 'https://user:secret@facebook.com/kps/posts/555', 'https://127.0.0.1/posts/555'] as $url) {
            $this->assertNull(FacebookReference::url($url));
        }
    }

    public function test_employee_can_check_links_without_integration_access_and_credentials_never_leave_server(): void
    {
        $this->connect();
        $staff = $this->actor('OFFICE_STAFF');
        $this->actingAs($staff)->postJson('/api/reports/check-links', ['urls' => ['https://www.facebook.com/share/r/Example/', 'https://example.com/evidence']])
            ->assertOk()->assertJsonPath('data.0.status', 'matched')->assertJsonPath('data.0.page_name', 'KPS Page')
            ->assertJsonPath('data.1.status', 'unsupported')->assertDontSee($this->token)->assertDontSee('access_token');
        $this->assertDatabaseCount('social_posts', 0);
        $this->assertDatabaseCount('social_metric_snapshots', 0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'example.com'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/share/') && ! $request->hasHeader('Authorization'));
        $this->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/999']])
            ->assertOk()->assertJsonPath('data.0.status', 'identified');
        $this->getJson('/api/integrations')->assertForbidden();
    }

    public function test_link_check_skips_database_lookups_when_no_links_require_catalogue_matching(): void
    {
        $checker = app(ReportLinkCheck::class);
        $other = 'https://example.com/evidence';
        $page = 'https://facebook.com/kps';
        $post = 'https://facebook.com/reel/555';
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertSame([
                ['url' => $other, 'status' => 'unsupported'],
                ['url' => $page, 'status' => 'unverified', 'canonical_url' => $page],
            ], $checker->check($this->admin, [$other, $page]));
            config(['social_metrics.enabled' => false]);
            $this->assertSame([['url' => $post, 'status' => 'unverified']], $checker->check($this->admin, [$post]));
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        Http::assertNothingSent();
    }

    public function test_link_check_reuses_catalogue_filled_during_lock_acquisition_and_preserves_row_order(): void
    {
        $this->connect();
        Event::listen(CacheMissed::class, static function (CacheMissed $event): void {
            if (str_starts_with($event->key, 'facebook-catalog:v1:')) {
                Cache::put($event->key, [['id' => '100_777', 'permalink_url' => 'https://facebook.com/kps/posts/777']], 120);
            }
        });
        $urls = ['https://example.com/file', 'https://facebook.com/reel/777', 'https://facebook.com/reel/555', 'https://facebook.com/reel/777'];
        $rows = $this->postJson('/api/reports/check-links', ['urls' => $urls])->assertOk()->json('data');
        $this->assertSame($urls, array_column($rows, 'url'));
        $this->assertSame(['unsupported', 'matched', 'identified', 'matched'], array_column($rows, 'status'));
        $this->assertSame('KPS Page', $rows[1]['page_name']);
        $this->assertSame($rows[1], $rows[3]);
        $this->assertSame('SOCIAL_POST_NOT_MATCHED', $rows[2]['reason_code']);
        $this->assertSame(1, $rows[2]['progress']['catalogue_posts']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/published_posts'));
    }

    public function test_link_check_discards_matches_when_the_connection_changes_during_fetch(): void
    {
        $this->connect();
        $this->interrupt = 'disconnect';
        $this->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/555']])
            ->assertOk()->assertJsonPath('data.0.status', 'identified')
            ->assertJsonPath('data.0.reason_code', 'SOCIAL_CONNECTION_UNAVAILABLE')
            ->assertJsonMissingPath('data.0.page_name');
    }

    public function test_share_and_original_match_one_post_and_preserve_original_report_hash_scope(): void
    {
        $this->connect();
        $item = $this->item($this->admin, 'https://facebook.com/share/r/Example');
        $item->update(['evidence_links' => ['https://facebook.com/share/r/Example', 'https://facebook.com/reel/555']]);
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 1);
        $this->assertDatabaseCount('social_post_sources', 2);
        $this->assertDatabaseCount('social_metric_snapshots', 1);
        $this->assertDatabaseHas('social_post_sources', ['link_hash' => hash('sha256', 'https://facebook.com/share/r/Example')]);
        $this->assertCount(1, app(SocialMetricsRead::class)->forItems(collect([$item]), '2026-11-05', '2026-11-05'));
        $item->update(['evidence_links' => ['https://facebook.com/share/r/Changed']]);
        $this->assertSame([], app(SocialMetricsRead::class)->forItems(collect([$item]), '2026-11-05', '2026-11-05'));
    }

    public function test_unresolved_share_is_reported_without_trusting_external_redirects_or_guessing_private_status(): void
    {
        $this->connect();
        $this->shareTarget = 'https://outside.example/reel/555';
        $this->item($this->admin, 'https://facebook.com/share/p/Unresolved');
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 0);
        $this->assertSame(1, SocialConnection::query()->first()->sync_counts['unresolved_share_links']);
        $this->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/share/p/Unresolved']])
            ->assertOk()->assertJsonPath('data.0.status', 'unverified');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'outside.example'));
    }

    public function test_disabled_or_disconnected_connections_and_expired_tokens_never_report_a_positive_match(): void
    {
        $this->connect();
        $url = ['urls' => ['https://facebook.com/reel/555']];
        $this->providerFailure = true;
        $this->postJson('/api/reports/check-links', $url)->assertOk()->assertJsonPath('data.0.status', 'identified')->assertJsonPath('data.0.reason_code', 'SOCIAL_RECONNECT_REQUIRED')->assertDontSee('raw-provider-secret');
        $this->providerFailure = false;
        $this->postJson('/api/reports/check-links', $url)->assertOk()->assertJsonPath('data.0.status', 'matched');
        $this->deleteJson('/api/integrations/'.$this->entry->id.'/social/connect')->assertNoContent();
        $this->postJson('/api/reports/check-links', $url)->assertOk()->assertJsonPath('data.0.status', 'identified');
        config(['social_metrics.enabled' => false]);
        $this->postJson('/api/reports/check-links', $url)->assertOk()->assertJsonPath('data.0.status', 'unverified');
    }

    public function test_check_requires_report_permission_and_valid_bounded_input(): void
    {
        $staff = $this->actor('OFFICE_STAFF');
        $this->actingAs($staff)->postJson('/api/reports/check-links', ['urls' => ['javascript:alert(1)']])->assertUnprocessable();
        $this->postJson('/api/reports/check-links', ['urls' => array_fill(0, 11, 'https://facebook.com/reel/555')])->assertUnprocessable();
        $this->postJson('/api/reports/check-links', ['urls' => ['https://user:secret@facebook.com/reel/555']])->assertUnprocessable();
        DB::table('organization_memberships')->where('user_id', $staff->id)->update(['is_active' => false]);
        $this->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/555']])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_link_checks_cannot_use_a_different_organization_or_an_inactive_connection_principal(): void
    {
        $this->connect();
        $staff = $this->actor('OFFICE_STAFF');
        DB::table('organization_memberships')->where('user_id', $this->admin->id)->update(['is_active' => false]);
        $this->actingAs($staff)->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/555']])
            ->assertOk()->assertJsonPath('data.0.status', 'identified');
        $this->actingAs($this->actor('NO_REPORT_PERMISSION'))->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/555']])->assertForbidden();
        DB::table('organization_memberships')->where('user_id', $this->admin->id)->update(['is_active' => true]);
        $other = $this->createMembership(User::factory()->create(), organizationCode: 'OTHER');
        $this->entry->update(['organization_id' => $other['organization_id']]);
        $this->actingAs($staff)->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/reel/555']])
            ->assertOk()->assertJsonPath('data.0.status', 'identified');
    }

    public function test_share_opaque_and_numeric_urls_refer_to_one_owned_post_in_check_and_sync(): void
    {
        $this->connect();
        $this->numericAliasMode = true;
        $this->shareTarget = 'https://facebook.com/official/posts/pfbidExample';
        $share = 'https://facebook.com/share/p/Example';
        $this->postJson('/api/reports/check-links', ['urls' => [$share]])->assertOk()->assertJsonPath('data.0.status', 'matched');
        $item = $this->item($this->admin, $share);
        $item->update(['evidence_links' => [$share, 'https://facebook.com/official/posts/pfbidExample', 'https://facebook.com/987/posts/555']]);
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertDatabaseCount('social_posts', 1);
        $this->assertDatabaseCount('social_post_sources', 3);
        $this->assertDatabaseCount('social_metric_snapshots', 1);
        $this->assertSame(3, SocialConnection::query()->first()->sync_counts['matched_links']);
        $this->assertCount(1, app(SocialMetricsRead::class)->forItems(collect([$item]), '2026-11-05', '2026-11-05'));
        $item->update(['evidence_links' => []]);
        $this->assertSame([], app(SocialMetricsRead::class)->forItems(collect([$item]), '2026-11-05', '2026-11-05'));
    }

    public function test_public_login_wall_has_a_finite_safe_result_and_progress(): void
    {
        $this->connect();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v26.0/100/published_posts*' => Http::response(['data' => [
                ['id' => '100_555', 'permalink_url' => 'https://facebook.com/987/posts/555'],
                ['id' => '100_556', 'permalink_url' => 'https://facebook.com/987/posts/556'],
            ]]),
            'https://www.facebook.com/987/posts/*' => Http::response('private-provider-html', 302, ['Location' => 'https://www.facebook.com/login/?next=/987/posts/555']),
        ]);
        $this->postJson('/api/reports/check-links', ['urls' => ['https://facebook.com/official/posts/pfbidExample']])
            ->assertOk()->assertJsonPath('data.0.reason_code', 'SOCIAL_PUBLIC_ACCESS_REQUIRED')
            ->assertJsonPath('data.0.progress.catalogue_posts', 2)->assertJsonPath('data.0.progress.checked_posts', 2)
            ->assertJsonPath('data.0.progress.pending_posts', 0)->assertJsonPath('data.0.progress.failures.login_required', 2)
            ->assertDontSee('private-provider-html')->assertDontSee($this->token);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/login/')
            || (parse_url($request->url(), PHP_URL_HOST) !== 'graph.facebook.com' && $request->hasHeader('Authorization')));
        $this->assertDatabaseCount('social_posts', 0);
    }

    public function test_report_metrics_skip_unavailable_post_without_fake_sample_and_continue(): void
    {
        $this->connect();
        $first = $this->item($this->admin);
        $item = $this->item($this->actor('OFFICE_STAFF'), 'https://facebook.com/kps/posts/777');
        // Explicit selections avoid unrelated HTML alias resolution during this regression.
        foreach ([$item->id => '100_777', $first->id => '100_555'] as $id => $external) {
            $row = DailyReportItem::query()->findOrFail($id);
            $row->update(['facebook_selections' => [['source_url' => $row->evidence_links[0], 'entry_id' => $this->entry->id, 'page_id' => '100',
                'external_id' => $external, 'post_url' => 'https://facebook.com/kps/posts/'.substr($external, 4)]]]);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $unavailable = true;
        $failedPostAttempts = 0;
        Http::fake(function ($request) use (&$unavailable, &$failedPostAttempts) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/published_posts')) {
                return Http::response(['data' => [['id' => '100_777']]]);
            }
            if ($path === '/v26.0/100_555/reactions') {
                $failedPostAttempts++;
                if ($unavailable) {
                    return Http::response(['error' => ['code' => 100, 'error_subcode' => 33]], 400);
                }
            }

            return str_ends_with($path, '/insights') ? Http::response(['data' => []])
                : Http::response(['summary' => ['total_count' => 3]]);
        });
        $runId = (string) Str::uuid();
        app(SocialMetricsSync::class)->run($this->entry->id, $runId);
        $connection = SocialConnection::query()->firstOrFail();
        $this->assertNull($connection->error_code);
        $this->assertSame(1, $connection->sync_counts['sampled']);
        $this->assertSame('100_555', $connection->sync_counts['skipped_posts'][0]['external_id']);
        $this->assertDatabaseCount('social_metric_snapshots', 1);
        $failed = DB::table('social_posts')->where('external_id', '100_555')->first();
        $this->assertNull($failed->sampled_at);
        $this->assertDatabaseMissing('social_metric_snapshots', ['social_post_id' => $failed->id]);

        app(SocialMetricsSync::class)->run($this->entry->id, $runId);
        $this->assertDatabaseHas('facebook_post_tracking', ['social_connection_id' => $connection->id, 'external_id' => '100_555', 'failure_count' => 1, 'retry_at' => null]);
        $this->travel(1)->hours();
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertSame(3, $failedPostAttempts);
        $this->travel(1)->hours();
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertSame(3, $failedPostAttempts);
        $this->assertSame(1, $connection->refresh()->sync_counts['sampled']);
        $this->assertSame([], $connection->sync_counts['skipped_posts']);
        $this->assertSame(0, $connection->sync_counts['deferred']);
        $this->assertDatabaseMissing('social_metric_snapshots', ['social_post_id' => $failed->id]);

        $this->travel(1)->days();
        $unavailable = false;
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertSame(4, $failedPostAttempts);
        $this->assertSame(2, $connection->refresh()->sync_counts['sampled']);
        $this->assertDatabaseHas('social_metric_snapshots', ['social_post_id' => $failed->id]);
        $this->travel(1)->hours();
        app(SocialMetricsSync::class)->run($this->entry->id);
        $this->assertSame(5, $failedPostAttempts);
    }

    public function test_report_sampling_discards_in_flight_response_after_stop_and_resume_and_preserves_history(): void
    {
        $this->connect();
        $item = $this->item($this->admin);
        $connection = SocialConnection::query()->firstOrFail();
        $tracking = app(FacebookPostTracking::class);
        $sync = app(SocialMetricsSync::class);
        $sync->run($this->entry->id);
        $this->travel(1)->hours();
        $this->interrupt = 'stop_then_resume';
        $sync->run($this->entry->id);
        $this->assertNull($connection->refresh()->error_code);
        $this->assertSame(0, $connection->sync_counts['sampled']);
        $this->assertDatabaseCount('social_metric_snapshots', 1);

        $this->interrupt = '';
        $tracking->setStopped($connection, '100_555', true, $this->admin->id);
        $this->travel(1)->hours();
        $sync->run($this->entry->id);
        $attempts = Http::recorded(fn ($request) => str_contains($request->url(), '/100_555/reactions'));
        $this->assertCount(2, $attempts);
        $this->assertSame(0, $connection->refresh()->sync_counts['sampled']);
        $this->assertDatabaseCount('social_metric_snapshots', 1);
        $row = app(SocialMetricsRead::class)->forItems(collect([$item]), '2026-11-05', '2026-11-05')[0];
        $this->assertSame(1, $row['sample_count']);
        $this->assertSame(10, $row['current']['likes']);
        $this->assertNull($row['observed_delta']['likes']);

        $tracking->setStopped($connection, '100_555', false, $this->admin->id);
        $sync->run($this->entry->id);
        $this->assertSame(1, $connection->refresh()->sync_counts['sampled']);
        $this->assertDatabaseCount('social_metric_snapshots', 2);
    }
}
