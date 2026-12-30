<?php

namespace App\Services\Social\Analytics;

use App\Jobs\SyncFacebookAnalytics;
use App\Models\FacebookAnalyticsState;
use App\Models\IntegrationEntry;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\Social\FacebookApiException;
use App\Services\Social\FacebookMetricsClient;
use App\Services\Social\FacebookPostSampler;
use App\Services\Social\FacebookPostTracking;
use App\Services\Social\FacebookReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FacebookAnalyticsSync
{
    public function __construct(private readonly FacebookMetricsClient $facebook, private readonly FacebookAnalyticsAccess $access, private readonly FacebookSamplingPolicy $sampling, private readonly FacebookPostTracking $tracking) {}

    public function enqueue(int $entryId, int $requestedBy, bool $scheduled = false, int $delaySeconds = 0): bool
    {
        return $this->prepare($entryId, $requestedBy, true, $scheduled, $delaySeconds) !== null;
    }

    private function prepare(int $entryId, int $requestedBy, bool $dispatch, bool $scheduled = false, int $delaySeconds = 0): ?string
    {
        if (! $this->access->enabled() || ($scheduled && ! $this->sampling->enabled($entryId))) {
            return null;
        }
        $actor = User::query()->find($requestedBy);
        if ($actor === null) {
            return null;
        }

        return DB::transaction(function () use ($entryId, $requestedBy, $actor, $dispatch, $scheduled, $delaySeconds): ?string {
            $entry = IntegrationEntry::query()->whereKey($entryId)->lockForUpdate()->first();
            if ($entry === null || ! $this->access->entries($actor)->whereKey($entryId)->exists()) {
                return null;
            }
            $connection = SocialConnection::query()->where('integration_entry_id', $entryId)->where('organization_id', $entry->organization_id)->lockForUpdate()->first();
            if ($connection === null || $connection->status !== 'connected' || $connection->access_token === null || ! $this->access->principalAvailable($connection)) {
                return null;
            }
            $state = FacebookAnalyticsState::query()->firstOrCreate(['social_connection_id' => $connection->id]);
            $state = FacebookAnalyticsState::query()->whereKey($state->id)->lockForUpdate()->firstOrFail();
            $anchor = CarbonImmutable::now();
            if ($state->leased_until?->isFuture() || ($state->status === 'queued' && $state->updated_at->gt(now()->subMinutes(6)) && ($dispatch || isset($state->counts['run_id'])))) {
                return null;
            }
            if (! $scheduled && $this->sampling->enabled($entryId)) {
                abort_if($this->sampling->manualCooldown($state) !== null, 409, 'Facebook đang giới hạn lượt gọi. Vui lòng chờ hết thời gian tạm nghỉ trước khi khôi phục.');
            }
            if ($scheduled) {
                $plan = $state->sampling_schedule ?? [];
                $binding = $connection->revision.':'.$entry->version.':'.$requestedBy;
                if (($plan['binding'] ?? null) !== $binding) {
                    $plan = ['binding' => $binding, 'activated_at' => $anchor->toIso8601String(), 'failures' => 0, 'paused' => false];
                }
                $plan['last_checked_at'] = $anchor->toIso8601String();
                // Expired jobs must be fenced even when they were recovery attempts.
                if (in_array($state->status, ['queued', 'running'], true) && ($state->counts['mode'] ?? null) === 'scheduled') {
                    $this->sampling->save($state, $plan, $anchor->addMinutes(5));
                    $state->fill(['status' => 'failed', 'error_code' => 'FACEBOOK_ANALYTICS_JOB_FAILED', 'lease_token' => null, 'leased_until' => null,
                        'counts' => [...$state->counts, 'phase' => 'failed', 'finished_at' => $anchor->toIso8601String()]])->save();
                    $this->sampling->failed($state, 'FACEBOOK_ANALYTICS_JOB_FAILED');
                    $this->event($entryId, $state, 'failed', (int) $state->counts['batches_completed'] + 1);

                    return null;
                }
                $recovering = $plan['paused'] ?? false;
                if ($recovering && ! isset($plan['pause_id'])) {
                    $this->sampling->pause($state, $plan, $state->error_code ?? 'FACEBOOK_ANALYTICS_SYNC_FAILED', $state->updated_at?->toImmutable() ?? $anchor);
                    $plan = $state->sampling_schedule;
                }
                $retry = isset($plan['retry_after']) ? CarbonImmutable::parse($plan['retry_after']) : null;
                if ($recovering) {
                    if (! isset($plan['recovery_at']) || $plan['pause_code'] !== 'SOCIAL_RATE_LIMITED') {
                        $this->sampling->save($state, $plan, $anchor->addMinutes(5));

                        return null;
                    }
                    $retry = CarbonImmutable::parse($plan['recovery_at'])->max($retry ?? $anchor);
                }
                if ($retry?->gt($anchor)) {
                    $this->sampling->save($state, $plan, $retry);

                    return null;
                }
                $query = DB::table('facebook_analytics_posts')->where('social_connection_id', $connection->id)->where('organization_id', $connection->organization_id)
                    ->whereBetween('published_at', [$anchor->setTimezone('Asia/Ho_Chi_Minh')->subDays(89)->startOfDay()->utc(), $anchor]);
                $discoveryDue = $recovering || ! $state->catalogue_complete || $state->catalogued_at === null || $state->catalogued_at->lt($this->sampling->slots($anchor)['young']);
                if (! $discoveryDue && ! $this->scheduledPending($query, $anchor, self::definition(), app(FacebookMilestoneSampling::class)->enabled())->exists()) {
                    $this->sampling->save($state, $plan, $this->sampling->nextPageCheck($connection, $anchor, $this->sampling->nextCheck($anchor)));

                    return null;
                }
                if ($recovering) {
                    // Reserve this probe, but consume it only when the first batch can start.
                    $plan['recovery_at'] = null;
                }
            }
            if ((! $scheduled || ($discoveryDue ?? true)) && ($state->catalogue_complete || $state->from_date === null || $state->to_date !== now('Asia/Ho_Chi_Minh')->toDateString())) {
                $state->fill(['cursor' => null, 'from_date' => now('Asia/Ho_Chi_Minh')->subDays(config('facebook_analytics.lookback_days') - 1)->toDateString(), 'to_date' => now('Asia/Ho_Chi_Minh')->toDateString(), 'catalogue_complete' => false]);
            }
            $runId = (string) Str::uuid();
            $state->fill(['status' => 'queued', 'lease_token' => null, 'leased_until' => null, 'error_code' => null,
                'counts' => ['milestone_policy' => app(FacebookMilestoneSampling::class)->enabled() ? FacebookMilestoneSampling::VERSION : null, 'mode' => $scheduled ? 'scheduled' : 'manual', 'schedule_anchor' => $anchor->toIso8601String(), 'run_id' => $runId, 'requested_by' => $requestedBy, 'connection_revision' => (int) $connection->revision,
                    'entry_version' => (int) $entry->version, 'target_bucket' => now()->utc()->startOfHour()->toIso8601String(),
                    'definition' => self::definition(), 'batches_completed' => 0, 'processed_posts' => 0, 'skipped_post_ids' => [], 'skipped_posts' => 0,
                    'from_date' => $state->from_date, 'to_date' => $state->to_date, 'phase' => 'catalogue', 'started_at' => now()->toIso8601String(), 'finished_at' => null]])->save();
            $this->progress($connection, $state);
            if ($scheduled) {
                $this->sampling->save($state, [...$plan, 'last_attempt_at' => $anchor->toIso8601String()], $anchor->addMinutes(5));
            }
            if ($dispatch) {
                $job = SyncFacebookAnalytics::dispatch($entryId, $requestedBy, $runId, 1);
                if ($scheduled && $delaySeconds > 0) {
                    $job->delay($anchor->addSeconds($delaySeconds));
                }
            }

            return $runId;
        });
    }

    public function run(int $entryId, int $requestedBy, ?string $runId = null, int $batchNumber = 1): void
    {
        // Old queue payloads can start a new cycle, but cannot take over an active one.
        $runId ??= $this->prepare($entryId, $requestedBy, false);
        if ($runId === null) {
            return;
        }
        $actor = User::query()->find($requestedBy);
        $lease = (string) Str::uuid();
        $connection = null;
        $entryVersion = 0;
        $state = DB::transaction(function () use ($entryId, $requestedBy, $runId, $batchNumber, $lease, &$connection, &$entryVersion): ?FacebookAnalyticsState {
            $entry = IntegrationEntry::query()->whereKey($entryId)->lockForUpdate()->first();
            if ($entry === null) {
                return null;
            }
            $connection = SocialConnection::query()->where('integration_entry_id', $entryId)->lockForUpdate()->first();
            if ($connection === null) {
                return null;
            }
            $row = FacebookAnalyticsState::query()->where('social_connection_id', $connection->id)->lockForUpdate()->first();
            if ($row === null || ($row->counts['run_id'] ?? null) !== $runId
                || (int) ($row->counts['batches_completed'] ?? 0) + 1 !== $batchNumber
                || ! in_array($row->status, ['queued', 'running'], true) || $row->leased_until?->isFuture()) {
                return null;
            }
            $entryVersion = (int) ($row->counts['entry_version'] ?? 0);
            // After a sleeping worker wakes, several delayed first batches can
            // be available at once. Keep the same run, budget and heartbeat.
            if ($batchNumber === 1 && ($row->counts['mode'] ?? null) === 'scheduled' && $this->sampling->enabled($entryId)) {
                $gap = FacebookSamplingDispatcher::START_INTERVAL_SECONDS;
                $key = 'facebook-analytics:scheduled-start';
                if (! Cache::add($key, now()->addSeconds($gap)->timestamp, $gap)) {
                    $wait = max(1, min($gap, (int) Cache::get($key) - now()->timestamp));
                    SyncFacebookAnalytics::dispatch($entryId, $requestedBy, $runId, 1)->delay(now()->addSeconds($wait));

                    return null;
                }
                $plan = $row->sampling_schedule ?? [];
                if ($plan['paused'] ?? false) {
                    $plan['recovery_attempts'] = (int) ($plan['recovery_attempts'] ?? 0) + 1;
                    $row->sampling_schedule = $plan;
                }
            }
            $row->fill(['status' => 'running', 'lease_token' => $lease, 'leased_until' => now()->addMinutes(6)])->save();

            return $row;
        });
        if ($state === null || $connection === null) {
            return;
        }
        $diagnostics = ['entry_id' => $entryId, 'run_id' => $runId, 'batch' => $batchNumber, 'page_id' => $connection->page_id];
        try {
            if ($actor === null || (int) ($state->counts['requested_by'] ?? 0) !== $requestedBy) {
                throw new RuntimeException('FACEBOOK_ANALYTICS_ACCESS_CHANGED');
            }
            $this->event($entryId, $state, 'batch_started', $batchNumber);
            $this->fence($connection, $state, $lease, $entryVersion, $actor);
            for ($page = 0; ! $state->catalogue_complete && $page < min(3, config('facebook_analytics.pages_per_job')); $page++) {
                $batch = $this->facebook->pickerPosts($connection->access_token, $connection->page_id, $state->from_date, $state->to_date, $state->cursor);
                DB::transaction(function () use ($connection, $state, $lease, $entryVersion, $actor, $batch): void {
                    $this->fence($connection, $state, $lease, $entryVersion, $actor, true);
                    foreach ($batch['posts'] as $post) {
                        $normalized = $this->normalize($post, $connection, $state);
                        if ($normalized === null) {
                            continue;
                        }
                        $existing = DB::table('facebook_analytics_posts')->where('social_connection_id', $connection->id)->where('external_id', $post['id'])->first();
                        if ($existing === null && DB::table('facebook_analytics_posts')->where('social_connection_id', $connection->id)->where('published_at', '>=', CarbonImmutable::parse($state->from_date, 'Asia/Ho_Chi_Minh')->utc())->count() >= config('facebook_analytics.max_posts')) {
                            throw new RuntimeException('FACEBOOK_ANALYTICS_CATALOGUE_LIMIT');
                        }
                        if ($existing === null) {
                            DB::table('facebook_analytics_posts')->insert(['social_connection_id' => $connection->id, 'organization_id' => $connection->organization_id, 'external_id' => $post['id'], ...$normalized, 'created_at' => now(), 'updated_at' => now()]);
                        } else {
                            DB::table('facebook_analytics_posts')->where('id', $existing->id)->update([...$normalized, 'updated_at' => now()]);
                        }
                    }
                    if ($batch['after'] !== null && $batch['after'] === $state->cursor) {
                        throw new RuntimeException('FACEBOOK_ANALYTICS_CURSOR_STALLED');
                    }
                    $state->update(['cursor' => $batch['after'], 'catalogue_complete' => $batch['after'] === null, 'catalogued_at' => now()]);
                    $this->progress($connection, $state);
                });
                if ($state->catalogue_complete) {
                    break;
                }
            }
            $posts = $this->pending($connection, $state)->orderBy('sampled_at')->orderByDesc('published_at')
                ->limit(min(10, config('facebook_analytics.samples_per_job')))->get();
            if (($state->counts['mode'] ?? null) === 'scheduled' && ($state->counts['milestone_policy'] ?? null) === FacebookMilestoneSampling::VERSION && app(FacebookMilestoneSampling::class)->enabled()) {
                $urgent = app(FacebookMilestoneSampling::class)->pending($this->excludeSkipped($this->catalogue($connection, $state), $state), CarbonImmutable::parse($state->counts['schedule_anchor']), self::definition())
                    ->orderBy('published_at')->limit(min(10, config('facebook_analytics.samples_per_job')))->get();
                $posts = $urgent->concat($posts)->unique('id')->take(min(10, config('facebook_analytics.samples_per_job')));
            }
            foreach ($posts as $post) {
                $this->fence($connection, $state, $lease, $entryVersion, $actor);
                // Earlier calls in a batch may have consumed the age window.
                if (! $this->pending($connection, $state)->where('facebook_analytics_posts.id', $post->id)->exists()) {
                    continue;
                }
                $retryAt = null;
                $version = $this->tracking->versionIfEligible($connection, $post->external_id, $retryAt);
                if ($version === null) {
                    continue;
                }
                $started = CarbonImmutable::now();
                $scheduledFor = null;
                if (($state->counts['mode'] ?? null) === 'scheduled' && $retryAt !== null) {
                    $scheduledFor = $retryAt;
                } elseif (($state->counts['mode'] ?? null) === 'scheduled') {
                    $previous = DB::table('facebook_analytics_samples')->where('post_id', $post->id)->where('definition', self::definition())->exists();
                    $anchor = CarbonImmutable::parse($state->counts['schedule_anchor']);
                    $cadenceDue = $this->sampling->pending(DB::table('facebook_analytics_posts')->where('id', $post->id), $anchor, self::definition())->exists();
                    $scheduledFor = $cadenceDue ? $this->sampling->timing($post, $anchor, $state->sampling_schedule['activated_at'] ?? null, ! $previous)
                        : app(FacebookMilestoneSampling::class)->target($post, $started);
                }
                $peerReadable = false;
                $metrics = app(FacebookPostSampler::class)->sample($connection->access_token, $connection->page_id, $post->external_id,
                    [...$diagnostics, 'post_id' => (int) $post->id, 'post_url' => $post->url], $peerReadable, $connection);
                if ($metrics === null) {
                    DB::transaction(function () use ($connection, $state, $lease, $entryVersion, $actor, $post, $version, $peerReadable): void {
                        $this->fence($connection, $state, $lease, $entryVersion, $actor, true);
                        $current = $peerReadable
                            ? $this->tracking->recordFailure($connection, $post->external_id, $state->counts['run_id'], $version)
                            : $this->tracking->versionIfEligible($connection, $post->external_id) === $version;
                        if (! $current) {
                            return;
                        }
                        $ids = array_values(array_unique([...($state->counts['skipped_post_ids'] ?? []), (int) $post->id]));
                        $state->fill(['counts' => [...$state->counts, 'skipped_post_ids' => $ids]])->save();
                        $this->progress($connection, $state);
                    });

                    continue;
                }
                // Bind both storage paths to one completed provider observation, even across a second/hour boundary.
                $observedAt = CarbonImmutable::now()->utc();
                DB::transaction(function () use ($connection, $state, $lease, $entryVersion, $actor, $post, $metrics, $scheduledFor, $started, $observedAt, $version): void {
                    $this->fence($connection, $state, $lease, $entryVersion, $actor, true);
                    if (! $this->tracking->recordSuccess($connection, $post->external_id, $version)) {
                        return;
                    }
                    if (($state->counts['milestone_policy'] ?? null) === FacebookMilestoneSampling::VERSION) {
                        app(FacebookMilestoneSampling::class)->capture($post, $metrics, $started, $observedAt, self::definition());
                    }
                    DB::table('facebook_analytics_samples')->insertOrIgnore(['post_id' => $post->id, 'definition' => self::definition(), 'bucket' => $observedAt->startOfHour(), 'sampled_at' => $observedAt, 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), ...($scheduledFor === null ? [] : ['scheduled_for' => $scheduledFor, 'sampling_late' => $this->sampling->late($scheduledFor, $observedAt)])]);
                    DB::table('facebook_analytics_posts')->where('id', $post->id)->update(['sampled_at' => $observedAt]);
                    $state->fill(['sampled_at' => $observedAt, 'counts' => [...$state->counts, 'processed_posts' => (int) ($state->counts['processed_posts'] ?? 0) + 1]])->save();
                    $this->progress($connection, $state);
                });
            }
            DB::transaction(function () use ($connection, $state, $lease, $entryVersion, $actor, $entryId, $requestedBy, $runId, $batchNumber): void {
                $this->fence($connection, $state, $lease, $entryVersion, $actor, true);
                $this->progress($connection, $state);
                $more = ! $state->catalogue_complete || $state->counts['pending_posts'] > 0;
                if ($more && $batchNumber >= max(1, min(1000, (int) config('facebook_analytics.max_batches', 600)))) {
                    throw new RuntimeException('FACEBOOK_ANALYTICS_SYNC_LIMIT');
                }
                $state->fill(['status' => $more ? 'queued' : 'idle', 'lease_token' => null, 'leased_until' => null,
                    'counts' => [...$state->counts, 'batches_completed' => $batchNumber,
                        'phase' => $more ? ($state->catalogue_complete ? 'samples' : 'catalogue') : 'completed',
                        'finished_at' => $more ? null : now()->toIso8601String()]])->save();
                if (! $more) {
                    $this->sampling->completed($connection, $state);
                }
                if ($more) {
                    // Yield to other queue users and never call Meta in an HTTP request.
                    SyncFacebookAnalytics::dispatch($entryId, $requestedBy, $runId, $batchNumber + 1)->delay(now()->addSeconds(5));
                }
            });
            $this->event($entryId, $state, $state->status === 'queued' ? 'batch_completed' : 'completed', $batchNumber);
        } catch (Throwable $error) {
            if ($error instanceof FacebookApiException) {
                Log::warning('facebook_analytics.provider_failed', [...$diagnostics, 'error_code' => $error->getMessage(), ...$error->diagnostics]);
            }
            $code = in_array($error->getMessage(), ['SOCIAL_RECONNECT_REQUIRED', 'SOCIAL_RATE_LIMITED', 'SOCIAL_PROVIDER_UNAVAILABLE', 'SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE', 'FACEBOOK_ANALYTICS_CATALOGUE_LIMIT', 'FACEBOOK_ANALYTICS_CURSOR_STALLED', 'FACEBOOK_ANALYTICS_ACCESS_CHANGED', 'FACEBOOK_ANALYTICS_SYNC_LIMIT', 'FACEBOOK_ANALYTICS_SCHEDULE_DISABLED'], true) ? $error->getMessage() : 'FACEBOOK_ANALYTICS_SYNC_FAILED';
            $this->fail($entryId, $runId, $batchNumber, $code, true);
        }
    }

    public function fail(int $entryId, ?string $runId, int $batchNumber, string $code = 'FACEBOOK_ANALYTICS_JOB_FAILED', bool $afterDispatch = false): void
    {
        if ($runId === null) {
            return;
        }
        DB::transaction(function () use ($entryId, $runId, $batchNumber, $code, $afterDispatch): void {
            IntegrationEntry::query()->whereKey($entryId)->lockForUpdate()->first();
            $connection = SocialConnection::query()->where('integration_entry_id', $entryId)->lockForUpdate()->first();
            if ($connection === null) {
                return;
            }
            $state = FacebookAnalyticsState::query()->where('social_connection_id', $connection->id)->lockForUpdate()->first();
            if ($state === null || ($state->counts['run_id'] ?? null) !== $runId
                || ! in_array($state->status, ['running', 'queued'], true)
                || ! ((int) ($state->counts['batches_completed'] ?? 0) === $batchNumber - 1
                    || ($afterDispatch && $state->status === 'queued' && (int) ($state->counts['batches_completed'] ?? 0) === $batchNumber))) {
                return;
            }
            $state->fill(['status' => 'failed', 'error_code' => $code, 'lease_token' => null, 'leased_until' => null,
                'counts' => [...$state->counts, 'phase' => 'failed', 'finished_at' => now()->toIso8601String()],
                ...(in_array($code, ['SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE', 'FACEBOOK_ANALYTICS_CURSOR_STALLED'], true) ? ['cursor' => null, 'from_date' => null, 'to_date' => null, 'catalogue_complete' => false] : [])])->save();
            if ((int) $connection->revision === (int) ($state->counts['connection_revision'] ?? -1) && $code === 'SOCIAL_RECONNECT_REQUIRED') {
                $connection->update(['status' => 'reconnect_required', 'error_code' => $code]);
            }
            $this->sampling->failed($state, $code);
            $this->event($entryId, $state, 'failed', $batchNumber);
        });
    }

    private function catalogue(SocialConnection $connection, FacebookAnalyticsState $state): Builder
    {
        $query = DB::table('facebook_analytics_posts')->where('facebook_analytics_posts.social_connection_id', $connection->id)->where('facebook_analytics_posts.organization_id', $connection->organization_id);
        if (($state->counts['mode'] ?? null) === 'scheduled') {
            $anchor = CarbonImmutable::parse($state->counts['schedule_anchor']);

            return $query->whereBetween('published_at', [$anchor->setTimezone('Asia/Ho_Chi_Minh')->subDays(89)->startOfDay()->utc(), $anchor]);
        }

        return $query->whereBetween('published_at', [CarbonImmutable::parse($state->from_date, 'Asia/Ho_Chi_Minh')->startOfDay()->utc(), CarbonImmutable::parse($state->to_date, 'Asia/Ho_Chi_Minh')->endOfDay()->utc()]);
    }

    private function pending(SocialConnection $connection, FacebookAnalyticsState $state, ?CarbonImmutable $at = null): Builder
    {
        $catalogue = $this->excludeSkipped($this->catalogue($connection, $state), $state);
        if (($state->counts['mode'] ?? null) === 'scheduled') {
            return $this->scheduledPending($catalogue, CarbonImmutable::parse($state->counts['schedule_anchor']), $state->counts['definition'],
                ($state->counts['milestone_policy'] ?? null) === FacebookMilestoneSampling::VERSION && app(FacebookMilestoneSampling::class)->enabled(), $at);
        }

        return $this->tracking->eligibleAnalytics($catalogue, $at)->whereNotExists(function ($query) use ($state): void {
            $query->selectRaw('1')->from('facebook_analytics_samples')->whereColumn('post_id', 'facebook_analytics_posts.id')
                ->where('definition', $state->counts['definition'])->where('sampled_at', '>=', CarbonImmutable::parse($state->counts['target_bucket'])->utc());
        });
    }

    private function scheduledPending(Builder $query, CarbonImmutable $anchor, string $definition, bool $milestones, ?CarbonImmutable $at = null): Builder
    {
        return $query->where(function ($q) use ($anchor, $definition, $milestones, $at): void {
            $q->where(fn ($cadence) => $this->sampling->pending($cadence, $anchor, $definition, $at));
            if ($milestones) {
                $q->orWhere(fn ($age) => app(FacebookMilestoneSampling::class)->pending($age, $anchor, $definition, $at));
            }
        });
    }

    private function excludeSkipped(Builder $query, FacebookAnalyticsState $state): Builder
    {
        // An isolated failure is attempted at most once within its sync cycle.
        return $query->whereNotIn('facebook_analytics_posts.id', $state->counts['skipped_post_ids'] ?? []);
    }

    public function refreshTrackingProgress(SocialConnection $connection): void
    {
        $state = FacebookAnalyticsState::query()->where('social_connection_id', $connection->id)->lockForUpdate()->first();
        if ($state !== null && in_array($state->status, ['idle', 'failed'], true) && isset($state->counts['run_id'])) {
            $this->progress($connection, $state);
        }
    }

    private function progress(SocialConnection $connection, FacebookAnalyticsState $state): void
    {
        $at = CarbonImmutable::now();
        $summary = $this->catalogue($connection, $state)->leftJoin('facebook_post_tracking as t', function ($join): void {
            $join->on('t.social_connection_id', '=', 'facebook_analytics_posts.social_connection_id')
                ->on('t.external_id', '=', 'facebook_analytics_posts.external_id');
        })->selectRaw('COUNT(*) - COUNT(t.stopped_at) AS active, COUNT(t.stopped_at) AS stopped,
            COUNT(CASE WHEN t.stopped_at IS NULL AND t.retry_at > ? THEN 1 END) AS deferred', [$at]);
        $all = (clone $summary)->first();
        $skippedIds = $state->counts['skipped_post_ids'] ?? [];
        $skippedSummary = $skippedIds === [] ? null : $summary->whereIntegerInRaw('facebook_analytics_posts.id', $skippedIds)->first();
        $total = (int) $all->active;
        $stopped = (int) $all->stopped;
        $pending = $this->pending($connection, $state, $at)->count();
        $skipped = (int) ($skippedSummary->active ?? 0);
        // A post entering backoff during this cycle already appears in the skipped count.
        $deferred = (int) $all->deferred - (int) ($skippedSummary->deferred ?? 0);
        $state->fill(['counts' => [...$state->counts, 'catalogue_posts' => $total, 'pending_posts' => $pending,
            'skipped_posts' => $skipped, 'deferred_posts' => $deferred, 'stopped_posts' => $stopped,
            'ready_posts' => $total - $pending - $skipped - $deferred]])->save();
    }

    private function event(int $entryId, FacebookAnalyticsState $state, string $event, int $batchNumber): void
    {
        Log::log($event === 'failed' ? 'warning' : 'info', 'facebook_analytics.sync', ['entry_id' => $entryId, 'run_id' => $state->counts['run_id'], 'batch' => $batchNumber, 'event' => $event,
            'mode' => $state->counts['mode'] ?? 'manual', 'status' => $state->status, 'catalogue_complete' => $state->catalogue_complete, 'catalogue_posts' => $state->counts['catalogue_posts'],
            'ready_posts' => $state->counts['ready_posts'], 'pending_posts' => $state->counts['pending_posts'],
            'skipped_posts' => $state->counts['skipped_posts'] ?? 0, 'deferred_posts' => $state->counts['deferred_posts'] ?? 0,
            'stopped_posts' => $state->counts['stopped_posts'] ?? 0, 'error_code' => $state->error_code]);
    }

    public static function definition(): string
    {
        return config('social_metrics.graph_version').':reactions_like,comments:'.(config('social_metrics.views_metric') ?: 'views_unavailable');
    }

    private function fence(SocialConnection $connection, FacebookAnalyticsState $state, string $lease, int $entryVersion, User $actor, bool $lock = false): void
    {
        if (($state->counts['mode'] ?? null) === 'scheduled' && ! $this->sampling->enabled((int) $connection->integration_entry_id)) {
            throw new RuntimeException('FACEBOOK_ANALYTICS_SCHEDULE_DISABLED');
        }
        $entry = IntegrationEntry::query()->whereKey($connection->integration_entry_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $fresh = SocialConnection::query()->whereKey($connection->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $freshState = FacebookAnalyticsState::query()->whereKey($state->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $this->access->enabled() || $entry === null || ! $entry->enabled || $entry->kind !== 'social' || $entry->platform !== 'facebook'
            || (int) $entry->organization_id !== (int) $connection->organization_id || (int) $entry->version !== $entryVersion
            || $fresh === null || $fresh->status !== 'connected' || (int) $fresh->revision !== (int) $connection->revision
            || (int) $fresh->organization_id !== (int) $entry->organization_id || $freshState?->lease_token !== $lease
            || ($freshState->counts['run_id'] ?? null) !== ($state->counts['run_id'] ?? null)
            || (int) ($freshState->counts['connection_revision'] ?? -1) !== (int) $fresh->revision
            || (int) ($freshState->counts['entry_version'] ?? -1) !== (int) $entry->version
            || ($freshState->counts['definition'] ?? null) !== self::definition()
            || ! $freshState->leased_until?->isFuture() || ! $this->access->principalAvailable($fresh)
            || ! $this->access->entries($actor)->whereKey($entry->id)->exists()) {
            throw new RuntimeException('FACEBOOK_ANALYTICS_ACCESS_CHANGED');
        }
    }

    private function normalize(array $post, SocialConnection $connection, FacebookAnalyticsState $state): ?array
    {
        if (! preg_match('/^'.preg_quote($connection->page_id, '/').'_[0-9]+$/D', (string) ($post['id'] ?? ''))) {
            return null;
        }
        $url = FacebookReference::url((string) ($post['permalink_url'] ?? ''));
        if ($url === null || strlen($url) > 1000) {
            return null;
        }
        try {
            $date = CarbonImmutable::parse($post['created_time'] ?? 'invalid');
        } catch (Throwable) {
            return null;
        }
        $local = $date->setTimezone('Asia/Ho_Chi_Minh')->toDateString();
        if ($local < $state->from_date || $local > $state->to_date) {
            return null;
        }
        $media = strtolower((string) ($post['attachments']['data'][0]['media_type'] ?? ''));
        $picture = $post['full_picture'] ?? null;
        $parts = is_string($picture) ? parse_url($picture) : [];
        $host = strtolower($parts['host'] ?? '');
        $safePicture = is_string($picture) && strlen($picture) <= 4096 && ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']) && (str_ends_with($host, '.fbcdn.net') || str_ends_with($host, '.fbsbx.com'));

        return ['url' => $url, 'message' => mb_substr((string) ($post['message'] ?? ''), 0, 5000), 'picture' => $safePicture ? $picture : null,
            'type' => str_contains($url, '/reel/') ? 'reel' : (in_array($media, ['video', 'photo'], true) ? $media : 'post'), 'published_at' => $date->utc()];
    }
}
