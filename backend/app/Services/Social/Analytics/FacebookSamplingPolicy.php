<?php

namespace App\Services\Social\Analytics;

use App\Models\FacebookAnalyticsState;
use App\Models\SocialConnection;
use App\Services\Social\FacebookPostTracking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FacebookSamplingPolicy
{
    // Only a Page paused by Meta throttling may probe again automatically.
    private const RECOVERY_HOURS = [6, 12];

    public function __construct(private readonly FacebookPostTracking $tracking) {}

    public function enabled(?int $entryId = null): bool
    {
        $ids = config('facebook_analytics.auto_sample_entry_ids', []);

        return config('social_metrics.enabled') && config('facebook_analytics.enabled') && config('facebook_analytics.auto_sample_enabled')
            && ($entryId === null || $ids === [] || in_array($entryId, $ids, true));
    }

    public function slots(CarbonImmutable $at): array
    {
        $local = $at->setTimezone('Asia/Ho_Chi_Minh');
        $evening = $local->startOfDay()->setTime(21, 0);
        $daily = $evening->gt($local) ? $evening->subDay() : $evening;
        $morning = $local->startOfDay()->setTime(9, 0);
        $young = $evening->lte($local) ? $evening : ($morning->lte($local) ? $morning : $evening->subDay());
        $weekly = $local->startOfWeek(0)->setTime(21, 0);
        if ($weekly->gt($local)) {
            $weekly = $weekly->subWeek();
        }

        return ['young' => $young->utc(), 'daily' => $daily->utc(), 'weekly' => $weekly->utc()];
    }

    public function tier(string $published, CarbonImmutable $at): string
    {
        $date = CarbonImmutable::parse($published, 'UTC')->setTimezone('Asia/Ho_Chi_Minh')->toDateString();
        $today = $at->setTimezone('Asia/Ho_Chi_Minh')->startOfDay();

        return $date >= $today->subDays(7)->toDateString() ? 'young' : ($date >= $today->subDays(30)->toDateString() ? 'daily' : 'weekly');
    }

    public function pending(Builder $query, CarbonImmutable $anchor, string $definition, ?CarbonImmutable $at = null): Builder
    {
        $slots = $this->slots($anchor);
        $day = $anchor->setTimezone('Asia/Ho_Chi_Minh')->startOfDay();
        $young = $day->subDays(7)->utc();
        $monthly = $day->subDays(30)->utc();

        $at ??= CarbonImmutable::now();

        return $this->tracking->eligibleAnalytics($query, $at)->where(function ($q) use ($slots, $young, $monthly, $definition, $at): void {
            $q->whereExists(function ($tracking) use ($at): void {
                $tracking->selectRaw('1')->from('facebook_post_tracking')
                    ->whereColumn('social_connection_id', 'facebook_analytics_posts.social_connection_id')
                    ->whereColumn('external_id', 'facebook_analytics_posts.external_id')
                    ->whereNull('stopped_at')->where('retry_at', '<=', $at);
            });
            foreach (['young', 'daily', 'weekly'] as $tier) {
                $q->orWhere(function ($q) use ($tier, $slots, $young, $monthly, $definition): void {
                    if ($tier === 'young') {
                        $q->where('facebook_analytics_posts.published_at', '>=', $young);
                    } elseif ($tier === 'daily') {
                        $q->whereBetween('facebook_analytics_posts.published_at', [$monthly, $young->subMicrosecond()]);
                    } else {
                        $q->where('facebook_analytics_posts.published_at', '<', $monthly);
                    }
                    $q->whereNotExists(function ($sample) use ($slots, $tier, $definition): void {
                        $sample->selectRaw('1')->from('facebook_analytics_samples')->whereColumn('post_id', 'facebook_analytics_posts.id')
                            ->where('definition', $definition)->where('sampled_at', '>=', $slots[$tier]);
                    });
                });
            }
        });
    }

    public function timing(object $post, CarbonImmutable $anchor, ?string $activatedAt, bool $neverSampled): CarbonImmutable
    {
        $expected = $this->slots($anchor)[$this->tier($post->published_at, $anchor)];
        foreach (array_filter([$activatedAt, $post->published_at, $neverSampled ? $post->created_at : null]) as $date) {
            $expected = $expected->max(CarbonImmutable::parse($date, 'UTC'));
        }

        return $expected;
    }

    public function late(CarbonImmutable $expected, CarbonImmutable $actual): bool
    {
        return $actual->gt($expected->addMinutes(30));
    }

    public function nextCheck(CarbonImmutable $at): CarbonImmutable
    {
        // Every Page is inspected twice daily to discover newly published posts.
        return $this->slots($at)['young']->addHours(12);
    }

    public function nextPageCheck(SocialConnection $connection, CarbonImmutable $at, CarbonImmutable $fallback): CarbonImmutable
    {
        $retry = DB::table('facebook_post_tracking as t')
            ->join('facebook_analytics_posts as p', function ($join): void {
                $join->on('p.social_connection_id', '=', 't.social_connection_id')->on('p.external_id', '=', 't.external_id');
            })
            ->where('t.social_connection_id', $connection->id)->where('p.organization_id', $connection->organization_id)
            ->whereBetween('p.published_at', [$at->setTimezone('Asia/Ho_Chi_Minh')->subDays(89)->startOfDay()->utc(), $at])
            ->whereNull('t.stopped_at')->where('t.retry_at', '>', $at)->min('t.retry_at');
        if ($retry !== null) {
            $fallback = $fallback->min(CarbonImmutable::parse($retry, 'UTC'));
        }

        return app(FacebookMilestoneSampling::class)->nextCheck($connection, $at, $fallback);
    }

    public function save(FacebookAnalyticsState $state, array $plan, CarbonImmutable $next): void
    {
        // Scheduler bookkeeping must not refresh queued/running heartbeat timestamps.
        DB::table('facebook_analytics_states')->where('id', $state->id)->update([
            'sampling_schedule' => json_encode($plan, JSON_THROW_ON_ERROR), 'sampling_next_check_at' => $next,
        ]);
        $state->refresh();
    }

    public function completed(SocialConnection $connection, FacebookAnalyticsState $state): void
    {
        if (! $this->enabled((int) $connection->integration_entry_id) || $state->sampling_schedule === null) {
            return;
        }
        $plan = [...$state->sampling_schedule, 'failures' => 0, 'paused' => false, 'retry_after' => null, 'last_success_at' => now()->toIso8601String()];
        unset($plan['pause_id'], $plan['pause_code'], $plan['recovery_at'], $plan['recovery_attempts']);
        $at = CarbonImmutable::now();
        $anchor = isset($state->counts['schedule_anchor']) ? CarbonImmutable::parse($state->counts['schedule_anchor']) : $at;
        // A cycle finishing after the next slot must not postpone that due check until tomorrow.
        $next = $this->nextCheck($anchor)->max($at);
        $this->save($state, $plan, $this->nextPageCheck($connection, $at, $next));
    }

    public function failed(FacebookAnalyticsState $state, string $code): void
    {
        $plan = $state->sampling_schedule ?? [];
        $scheduled = ($state->counts['mode'] ?? null) === 'scheduled';
        if (! $scheduled && ! ($plan['paused'] ?? false)) {
            return;
        }
        if ($code === 'FACEBOOK_ANALYTICS_SCHEDULE_DISABLED') {
            $retry = CarbonImmutable::now()->addMinutes(15);
            if (($plan['pause_code'] ?? null) === 'SOCIAL_RATE_LIMITED' && ($plan['recovery_attempts'] ?? 0) < count(self::RECOVERY_HOURS)) {
                $plan['recovery_at'] = $retry->toIso8601String();
            }
            $this->save($state, $plan, $retry);

            return;
        }
        $failures = (int) ($plan['failures'] ?? 0) + (int) $scheduled;
        $transient = in_array($code, ['SOCIAL_PROVIDER_UNAVAILABLE', 'SOCIAL_RATE_LIMITED', 'FACEBOOK_ANALYTICS_JOB_FAILED', 'FACEBOOK_ANALYTICS_SYNC_FAILED'], true);
        $retry = CarbonImmutable::now()->addMinutes($code === 'SOCIAL_RATE_LIMITED' ? 60 : min(240, 15 * (2 ** min(4, max(0, $failures - 1)))));
        $plan['failures'] = $failures;
        $plan['retry_after'] = $retry->toIso8601String();
        if (($plan['paused'] ?? false) || ! $transient || $failures >= 3) {
            $this->pause($state, $plan, $code, CarbonImmutable::now());

            return;
        }
        $this->save($state, $plan, $retry);
    }

    // Called with the state row locked. A pre-upgrade pause keeps its original
    // failure time; reading the dashboard or checking the schedule cannot reset it.
    public function pause(FacebookAnalyticsState $state, array $plan, string $code, CarbonImmutable $failedAt): void
    {
        $newIncident = ! isset($plan['pause_id']);
        $plan['pause_id'] ??= (string) Str::uuid();
        $plan['paused'] = true;
        $plan['pause_code'] = $code;
        $plan['recovery_attempts'] ??= 0;
        $hours = self::RECOVERY_HOURS[$plan['recovery_attempts']] ?? null;
        $recover = null;
        if ($code === 'SOCIAL_RATE_LIMITED' && $hours !== null) {
            $recover = $failedAt->addHours($hours);
            if (isset($plan['retry_after'])) {
                $recover = $recover->max(CarbonImmutable::parse($plan['retry_after']));
            }
        }
        $plan['recovery_at'] = $recover?->toIso8601String();
        $this->save($state, $plan, $recover ?? CarbonImmutable::now()->addMinutes(5));
        if ($newIncident) {
            app(FacebookSamplingAlert::class)->queue($state, $code, $plan['pause_id']);
        }
    }

    public function manualCooldown(FacebookAnalyticsState $state): ?CarbonImmutable
    {
        $plan = $state->sampling_schedule;
        if (! ($plan['paused'] ?? false) || ($plan['pause_code'] ?? $state->error_code) !== 'SOCIAL_RATE_LIMITED' || ! isset($plan['retry_after'])) {
            return null;
        }

        $retry = CarbonImmutable::parse($plan['retry_after']);

        return $retry->isFuture() ? $retry : null;
    }

    public function health(SocialConnection $connection, ?FacebookAnalyticsState $state, bool $principalAvailable): array
    {
        $enabled = $this->enabled((int) $connection->integration_entry_id);
        if (! $enabled) {
            return ['enabled' => false, 'status' => 'off', 'total_posts' => 0, 'due_posts' => 0, 'overdue_posts' => 0,
                'never_sampled_posts' => 0, 'late_posts' => 0, 'stopped_posts' => 0, 'deferred_posts' => 0, 'last_checked_at' => null, 'next_check_at' => null, 'last_sampled_at' => null];
        }
        $at = CarbonImmutable::now();
        $plan = $state?->sampling_schedule ?? [];
        $catalogue = DB::table('facebook_analytics_posts')->where('social_connection_id', $connection->id)->where('organization_id', $connection->organization_id)
            ->whereBetween('published_at', [$at->setTimezone('Asia/Ho_Chi_Minh')->subDays(89)->startOfDay()->utc(), $at]);
        $stopped = $this->tracking->stoppedAnalytics(clone $catalogue)->count();
        $deferred = $this->tracking->deferredAnalytics(clone $catalogue, $at)->count();
        $posts = $this->tracking->eligibleAnalytics($catalogue, $at)->limit(5001)->get(['id', 'external_id', 'published_at', 'created_at']);
        abort_if($posts->count() > 5000, 422, 'Danh mục vượt giới hạn kiểm tra lịch lấy mẫu.');
        $latestIds = DB::table('facebook_analytics_samples')->whereIn('post_id', $posts->pluck('id'))->where('definition', FacebookAnalyticsSync::definition())->selectRaw('MAX(id)')->groupBy('post_id');
        $latest = DB::table('facebook_analytics_samples')->whereIn('id', $latestIds)->get(['post_id', 'sampled_at', 'sampling_late'])->keyBy('post_id');
        $retryDue = DB::table('facebook_post_tracking')->where('social_connection_id', $connection->id)
            ->whereIn('external_id', $posts->pluck('external_id'))->whereNull('stopped_at')->where('retry_at', '<=', $at)
            ->pluck('retry_at', 'external_id');
        $ageDue = [];
        if (app(FacebookMilestoneSampling::class)->enabled()) {
            $ageDue = array_fill_keys(app(FacebookMilestoneSampling::class)->pending(DB::table('facebook_analytics_posts')->whereIn('id', $posts->pluck('id')), $at, FacebookAnalyticsSync::definition())->pluck('id')->all(), true);
            $ageIds = DB::table('facebook_analytics_milestones as m')->join('facebook_analytics_posts as p', 'p.id', '=', 'm.post_id')
                ->whereIn('m.post_id', $posts->pluck('id'))->whereColumn('m.published_at', 'p.published_at')->where('m.policy_version', FacebookMilestoneSampling::VERSION)
                ->where('m.definition', FacebookAnalyticsSync::definition())->where('m.sampled_at', '<=', $at)->selectRaw('MAX(m.id)')->groupBy('m.post_id');
            foreach (DB::table('facebook_analytics_milestones')->whereIn('id', $ageIds)->get(['post_id', 'sampled_at', 'quality']) as $age) {
                $regular = $latest->get($age->post_id);
                if ($regular === null || $age->sampled_at > $regular->sampled_at) {
                    $latest->put($age->post_id, (object) ['post_id' => $age->post_id, 'sampled_at' => $age->sampled_at, 'sampling_late' => $age->quality === 'late']);
                }
            }
        }
        $due = $overdue = $never = $late = 0;
        $last = null;
        $slots = $this->slots($at);
        foreach ($posts as $post) {
            $sample = $latest->get($post->id);
            $never += $sample === null ? 1 : 0;
            $late += $sample?->sampling_late === null ? 0 : (int) (bool) $sample->sampling_late;
            $last = $sample !== null && ($last === null || $sample->sampled_at > $last) ? $sample->sampled_at : $last;
            $cadenceDue = $sample === null || CarbonImmutable::parse($sample->sampled_at, 'UTC')->lt($slots[$this->tier($post->published_at, $at)]);
            $retryAt = $retryDue->get($post->external_id);
            if ($cadenceDue || $retryAt !== null || isset($ageDue[$post->id])) {
                $due++;
                $expected = $retryAt === null ? $this->timing($post, $at, $plan['activated_at'] ?? $at->toIso8601String(), $sample === null)
                    : CarbonImmutable::parse($retryAt, 'UTC');
                $overdue += ($cadenceDue || $retryAt !== null) && $this->late($expected, $at) ? 1 : 0;
            }
        }
        $blocked = $connection->status !== 'connected' || ! $principalAvailable;
        $busy = $state !== null && (($state->status === 'running' && $state->leased_until?->isFuture()) || ($state->status === 'queued' && $state->updated_at->gt(now()->subMinutes(6))));
        $checked = isset($plan['last_checked_at']) ? CarbonImmutable::parse($plan['last_checked_at']) : null;
        // No heartbeat is expected between planned checks. Only flag a missed dispatch deadline.
        $missedCheck = $checked === null || ($state?->sampling_next_check_at?->lt($at->subMinutes(10)) && $checked->lt($at->subMinutes(10)));
        $status = $blocked ? 'blocked' : ($busy ? $state->status : (($plan['paused'] ?? false) ? 'paused' : ($overdue > 0 ? 'overdue' : ($missedCheck ? 'unconfirmed' : 'waiting'))));

        return ['enabled' => true, 'status' => $status, 'total_posts' => $posts->count() + $deferred, 'stopped_posts' => $stopped, 'deferred_posts' => $deferred,
            'due_posts' => $due, 'overdue_posts' => $overdue,
            'never_sampled_posts' => $never, 'late_posts' => $late, 'last_checked_at' => $checked?->toIso8601String(),
            'error_code' => $state?->error_code, 'failures' => (int) ($plan['failures'] ?? 0),
            'retry_after' => $state === null ? null : $this->manualCooldown($state)?->toIso8601String(),
            'recovery_at' => $status === 'paused' ? ($plan['recovery_at'] ?? null) : null,
            'recovery_attempts' => (int) ($plan['recovery_attempts'] ?? 0), 'recovery_limit' => count(self::RECOVERY_HOURS),
            'next_check_at' => $blocked || ($plan['paused'] ?? false) ? null : ($state?->sampling_next_check_at ?? $at)->toIso8601String(),
            'last_sampled_at' => $last === null ? null : CarbonImmutable::parse($last, 'UTC')->toIso8601String()];
    }
}
