<?php

namespace App\Services\Assistant;

use App\Models\AiUsageRecord;
use App\Services\AI\AiGatewayException;
use App\Services\AI\AiGatewayRequest;
use App\Services\AI\OpenAiGateway;

/**
 * Reuse Responses transport, strict JSON parsing, refusal and metadata handling.
 * Chat has a different reservation policy and never writes a response cache.
 */
final class AssistantAiGateway extends OpenAiGateway
{
    private const MODELS = [
        'intent' => 'gpt-6-luna',
        'draft' => 'gpt-6.1-terra',
    ];

    // Standard USD per million input/output tokens, no cache discount assumed.
    private const RATES = [
        'gpt-6-luna' => [0.10, 0.50],
        'gpt-6.1-terra' => [1, 5],
    ];

    private const MAX_BYTES = ['intent' => 5000, 'draft' => 15000];

    public const MAX_OUTPUT = ['intent' => 512, 'draft' => 1024];

    public static function enabled(): bool
    {
        return app()->environment('staging', 'testing')
            && config('assistant.enabled') === true && config('assistant.v2.enabled') === true;
    }

    public function __construct(private string $kind, private AssistantAiBudget $budget)
    {
        if (! isset(self::MODELS[$kind]) || ! self::enabled()) {
            throw new AiGatewayException('AI_NOT_CONFIGURED', 'Assistant unavailable.', noExecution: true);
        }
        $model = self::MODELS[$kind];
        [$input, $output] = self::RATES[$model];
        parent::__construct([
            'api_key' => config('kps_ai.api_key'),
            'base_url' => 'https://api.openai.com/v1',
            'model' => $model, 'max_attempts' => 1, 'no_redirects' => true,
            'connect_timeout_seconds' => 3, 'timeout_seconds' => $kind === 'draft' ? 15 : 6,
            'monthly_budget_usd' => $budget->limit() / 1_000_000,
            'input_usd_per_million_tokens' => $input, 'output_usd_per_million_tokens' => $output,
            'max_input_bytes' => self::MAX_BYTES[$kind], 'max_output_tokens' => self::MAX_OUTPUT[$kind],
        ]);
    }

    public static function price(string $model, int $input, int $output): int
    {
        if (! isset(self::RATES[$model]) || $input < 0 || $output < 0) {
            throw new AiGatewayException('AI_INVALID_USAGE', 'Invalid assistant usage.');
        }
        [$inRate, $outRate] = self::RATES[$model];

        return (int) ceil($input * $inRate + $output * $outRate);
    }

    public static function maximum(string $kind): int
    {
        // One token per UTF-8 byte at most, plus room for the Responses envelope.
        return self::price(self::MODELS[$kind], self::MAX_BYTES[$kind] + 440, self::MAX_OUTPUT[$kind]);
    }

    protected function reasoningEffort(AiGatewayRequest $request, string $model): ?string
    {
        return 'none';
    }

    protected function reserve(AiGatewayRequest $request, string $fingerprint, string $model, int $maxOutputTokens): array
    {
        if (! self::enabled() || $request->feature !== 'assistant_'.$this->kind || $model !== self::MODELS[$this->kind]
            || ! preg_match('/^[a-f0-9]{64}$/D', $request->idempotencyKey)) {
            throw new AiGatewayException('AI_INVALID_REQUEST', 'Invalid assistant request.', noExecution: true);
        }

        return [
            'cached' => false,
            'record' => $this->budget->reserve($request, $model, self::maximum($this->kind)),
        ];
    }

    protected function complete(
        AiUsageRecord $record, array $result, int $durationMs, int $reservationVersion,
        int $providerAttempts, ?int $inputTokens, ?int $outputTokens,
    ): int {
        return $this->budget->settle($record, $inputTokens, $outputTokens, $durationMs, null);
    }

    protected function fail(
        AiUsageRecord $record, string $errorCode, int $durationMs, int $reservationVersion,
        int $providerAttempts, ?int $inputTokens = null, ?int $outputTokens = null,
        bool $conservativeWhenUsageMissing = false,
    ): void {
        // A definitive provider rejection without inference is not an ambiguous timeout.
        if (! $conservativeWhenUsageMissing && $inputTokens === null && $outputTokens === null
            && in_array($errorCode, ['AI_AUTHENTICATION_FAILED', 'AI_PROVIDER_QUOTA_EXCEEDED', 'AI_PROVIDER_REJECTED'], true)) {
            $inputTokens = $outputTokens = 0;
        }
        $this->budget->settle($record, $inputTokens, $outputTokens, $durationMs, $errorCode);
    }
}
