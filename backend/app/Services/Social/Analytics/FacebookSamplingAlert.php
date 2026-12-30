<?php

namespace App\Services\Social\Analytics;

use App\Jobs\SendFacebookSamplingAlert;
use App\Models\FacebookAnalyticsState;
use App\Models\MailMessage;
use App\Models\OrganizationMembership;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\MailOutbox;
use App\Services\Mail\ReportEmailPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

final class FacebookSamplingAlert
{
    public const KIND = 'facebook_sampling_alert';

    public function queue(FacebookAnalyticsState $state, string $code, string $incidentId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $stateId = (int) $state->id;
        $reason = self::reason($code);
        DB::afterCommit(static function () use ($stateId, $incidentId, $reason): void {
            try {
                Bus::dispatch(new SendFacebookSamplingAlert($stateId, $incidentId, config('app.env'), $reason));
            } catch (Throwable) {
                // Alert queue outages must never roll back or retry a sampling job.
                Log::warning('facebook_analytics.pause_alert_queue_unavailable', ['state_id' => $stateId]);
            }
        });
    }

    /** A replay can only process a still-queued message, never an ambiguous or accepted send. */
    public function deliver(int $stateId, string $incidentId, string $reason): bool
    {
        [$connection, $schedule] = $this->current($stateId, $incidentId);
        if (! $connection) {
            return false;
        }
        $outbox = app(MailOutbox::class);
        $org = (int) $connection->organization_id;
        $body = $this->body($connection, $schedule, $reason);
        $retry = false;
        $seen = [];
        foreach ($this->admins($org)->with('user')->orderBy('user_id')->get() as $member) {
            try {
                $user = $member->user;
                if (! $this->eligible($user, $connection)) {
                    continue;
                }
                $email = mb_strtolower(trim($user->email));
                if (isset($seen[$email])) {
                    continue;
                }
                $seen[$email] = true;
                $key = $this->key($stateId, $incidentId, $org, (int) $user->id);
                $message = MailMessage::query()->where('organization_id', $org)->where('request_key', $key)->first()
                    ?? $outbox->queueFacebookSamplingAlert($user, $key, $body, [
                        'state_id' => $stateId, 'pause_id' => $incidentId, 'environment' => config('app.env'),
                    ]);
                if ($message->kind === self::KIND && $message->status === 'queued') {
                    $outbox->process($message->id);
                    $retry = $message->refresh()->status === 'queued' || $retry;
                }
            } catch (Throwable) {
                Log::warning('facebook_analytics.pause_alert_mail_unavailable', ['state_id' => $stateId]);
                $retry = true;
            }
        }

        return $retry;
    }

    /** Also invoked immediately before Gmail sends, after any token refresh. */
    public function authorize(MailMessage $message): void
    {
        try {
            $context = $message->payload['facebook_sampling_context'] ?? [];
            $stateId = (int) ($context['state_id'] ?? 0);
            $incident = $context['pause_id'] ?? '';
            $org = (int) $message->organization_id;
            $recipient = (int) $message->recipient_user_id;
            [$connection] = $this->current($stateId, $incident);
            if ($connection && (int) $connection->organization_id === $org && (int) $message->created_by === $recipient
                && ($context['environment'] ?? null) === config('app.env')
                && $this->key($stateId, $incident, $org, $recipient) === $message->request_key) {
                $user = $this->admins($org)->where('user_id', $recipient)->first()?->user;
                if ($this->eligible($user, $connection) && $user->email === $message->payload['to']) {
                    return;
                }
            }
        } catch (Throwable) {
            // Fail closed without exposing decrypted mail or provider diagnostics.
        }
        throw new MailDeliveryException('FACEBOOK_SAMPLING_ALERT_CANCELLED', 'cancelled');
    }

    private function enabled(): bool
    {
        return config('kps_mail.enabled') && config('kps_mail.send_enabled')
            && ($this->production() || config('kps_mail.test_recipients', []) !== []);
    }

    private function production(): bool
    {
        return app()->environment('production') && config('environment_safety.database_environment') === 'production';
    }

    private function current(int $stateId, string $incident): array
    {
        if (! $this->enabled() || $incident === '') {
            return [null, []];
        }
        $state = FacebookAnalyticsState::query()->find($stateId, ['social_connection_id', 'sampling_schedule', 'status']);
        $schedule = $state?->sampling_schedule ?? [];
        if (! ($schedule['paused'] ?? false) || ($schedule['pause_id'] ?? null) !== $incident) {
            return [null, []];
        }
        $connection = SocialConnection::query()->join('integration_entries as e', 'e.id', '=', 'social_connections.integration_entry_id')
            ->where('social_connections.id', $state->social_connection_id)->whereColumn('e.organization_id', 'social_connections.organization_id')
            ->where('e.enabled', true)->where('e.kind', 'social')->where('e.platform', 'facebook')
            ->first(['social_connections.organization_id', 'integration_entry_id', 'page_name', 'revision', 'connected_by', 'e.version as entry_version']);
        if (! $connection || ! app(FacebookSamplingPolicy::class)->enabled((int) $connection->integration_entry_id)
            || ($schedule['binding'] ?? null) !== $connection->revision.':'.$connection->entry_version.':'.$connection->connected_by) {
            return [null, []];
        }

        return [$connection, [...$schedule, 'sync_status' => $state->status]];
    }

    private function admins(int $org): Builder
    {
        return OrganizationMembership::query()->where('organization_id', $org)->where('is_active', true)->where('is_default', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.code', 'ADMIN'));
    }

    private function eligible(?User $user, SocialConnection $connection): bool
    {
        return $user !== null && ReportEmailPolicy::reason($user->email) === null
            && ($this->production() || app(MailOutbox::class)->allowedTestEmail($user->email))
            && app(FacebookAnalyticsAccess::class)->entries($user)->where('organization_id', $connection->organization_id)
                ->whereKey($connection->integration_entry_id)->exists();
    }

    private function key(int $stateId, string $incident, int $org, int $userId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'kps:facebook-pause:'.config('app.env').":$org:$stateId:$incident:$userId")->toString();
    }

    private static function reason(string $code): string
    {
        return match ($code) {
            'SOCIAL_RATE_LIMITED' => 'Facebook đã giới hạn tần suất truy vấn.',
            'SOCIAL_RECONNECT_REQUIRED' => 'Cần kết nối lại Page trong mục Tích hợp.',
            'SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE', 'FACEBOOK_ANALYTICS_ACCESS_CHANGED' => 'Cần kiểm tra quyền truy cập Page và bài viết.',
            'SOCIAL_PROVIDER_UNAVAILABLE' => 'Dịch vụ Facebook tạm thời không phản hồi.',
            default => 'KPS chưa hoàn tất đồng bộ. Vui lòng kiểm tra trạng thái Page.',
        };
    }

    private function body(SocialConnection $connection, array $schedule, string $reason): string
    {
        // Page names are external input. Do not let them add links or new lines to the mail.
        $name = trim(preg_replace('/[^\p{L}\p{M}\p{N} -]+/u', ' ', (string) $connection->page_name));
        $reason = isset($schedule['pause_code']) ? self::reason($schedule['pause_code']) : $reason;
        $next = isset($schedule['recovery_at']) ? CarbonImmutable::parse($schedule['recovery_at']) : null;
        $action = match (true) {
            in_array($schedule['sync_status'], ['queued', 'running'], true) => 'KPS đã tiếp nhận một lượt khôi phục. Vui lòng chờ kết quả trước khi thử lại.',
            $next?->isFuture() === true => 'KPS sẽ thử lại sớm nhất lúc '.$next->setTimezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y').' (giờ Việt Nam).',
            $next !== null => 'Đã đến hạn thử lại. KPS sẽ kiểm tra trong lượt chạy kế tiếp.',
            ($schedule['pause_code'] ?? null) === 'SOCIAL_RATE_LIMITED' => 'Đã hết lượt khôi phục tự động. Vui lòng kiểm tra trước khi thử lại thủ công.',
            default => 'Kiểm tra kết nối và quyền truy cập trước khi khôi phục đồng bộ.',
        };

        return implode("\n\n", [
            'Kính gửi Quản trị viên,',
            'KPS ('.config('app.env').') đã tạm dừng lấy mẫu Facebook tự động cho '.($name ?: 'Page #'.$connection->integration_entry_id).'.',
            $reason.' Số lần lỗi liên tiếp: '.(int) ($schedule['failures'] ?? 0).'.',
            $action,
            'Mở Phân tích MXH và chọn Page để kiểm tra hoặc khôi phục đồng bộ.',
            rtrim((string) config('kps_mail.frontend_url'), '/').'/social-analytics/facebook',
        ]);
    }
}
