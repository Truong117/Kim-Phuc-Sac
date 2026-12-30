<?php

namespace App\Jobs;

use App\Services\Social\Analytics\FacebookSamplingAlert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendFacebookSamplingAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $stateId,
        public readonly string $incidentId,
        public readonly string $environment,
        public readonly string $reason,
    ) {
        $this->onConnection('social_metrics');
        $this->onQueue('social-metrics');
    }

    public function handle(FacebookSamplingAlert $alerts): void
    {
        if ($this->environment !== config('app.env')) {
            return;
        }
        try {
            $retry = $alerts->deliver($this->stateId, $this->incidentId, $this->reason);
        } catch (Throwable) {
            // Never put the provider, connection or encrypted payload in job logs.
            Log::warning('facebook_analytics.pause_alert_failed', ['state_id' => $this->stateId]);
            $retry = true;
        }
        if ($retry && $this->attempts() < $this->tries) {
            $this->release(60 * $this->attempts());
        }
    }
}
