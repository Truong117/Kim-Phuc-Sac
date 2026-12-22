<?php

namespace App\Services\AI;

use Illuminate\Validation\ValidationException;

/** Freeze only the models and rates used by this report, even for later retries. */
final class WorkReportModelRouting
{
    public const MANAGEMENT = 'summary:management';

    public static function resolve(array $config, int $days): array
    {
        $enabled = $config['routing_enabled'] ?? false;
        $routes = $config['routes'] ?? [];
        $rates = $config['rates'] ?? [];
        unset($config['routing_enabled'], $config['routes'], $config['rates']);
        if (! $enabled) {
            return $config;
        }

        $period = match ($days) {
            1 => 'daily',
            7 => 'weekly',
            default => 'monthly', // Includes custom multi-day ranges and calendar months.
        };
        $model = trim((string) ($routes[$period] ?? ''));
        $management = trim((string) ($routes['management'] ?? ''));
        $config['gateway'] = [...$config['gateway'], ...self::profile($model, $rates)];
        if ($period === 'daily' && $management !== $model) {
            $config['management'] = self::profile($management, $rates);
            $config = [...$config, ...WorkReportManagementContract::settings()];
        }

        return $config;
    }

    private static function profile(string $model, array $rates): array
    {
        // Never silently charge the legacy rate for a missing or mistyped model.
        return [
            'model' => $model,
            'input_usd_per_million_tokens' => (float) ($rates[$model]['input_usd_per_million_tokens'] ?? 0),
            'output_usd_per_million_tokens' => (float) ($rates[$model]['output_usd_per_million_tokens'] ?? 0),
        ];
    }

    public static function validateNewRun(array $settings): void
    {
        if (! config('work_report_ai.routing_enabled')) {
            return;
        }
        foreach (array_filter([$settings['gateway'], $settings['management'] ?? null]) as $profile) {
            if ($profile['model'] === '' || $profile['input_usd_per_million_tokens'] <= 0
                || $profile['output_usd_per_million_tokens'] <= 0) {
                throw ValidationException::withMessages(['model' => 'Mô hình hoặc đơn giá AI cho kỳ báo cáo chưa hợp lệ. Hãy kiểm tra cấu hình trước khi tổng hợp.']);
            }
        }
    }

    public static function forUnit(array $settings, string $unitKey): array
    {
        if ($unitKey === self::MANAGEMENT) {
            if (! isset($settings['management'])) {
                throw new AiGatewayException('AI_NOT_CONFIGURED', 'Missing management model.');
            }
            $settings['gateway'] = [...$settings['gateway'], ...$settings['management']];
        }

        return $settings;
    }
}
