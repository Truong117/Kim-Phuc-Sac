<?php

namespace App\Services\Assistant;

use App\Models\AiBudgetPeriod;
use App\Models\User;
use App\Services\AI\AiGatewayException;
use App\Services\AI\AiGatewayRequest;
use App\Services\KpsMembershipResolver;
use Throwable;

/** The pilot and source policies authorize each operation before this boundary. */
class AssistantAi
{
    public function __construct(private AssistantAiBudget $ledger, private KpsMembershipResolver $members) {}

    private function organization(User $user): int
    {
        $organization = $this->members->activeMembershipFor($user)?->organization_id;
        if (! $organization || ! AssistantAiGateway::enabled()) {
            throw new AiGatewayException('AI_NOT_CONFIGURED', 'Assistant unavailable.', noExecution: true);
        }

        return (int) $organization;
    }

    /** No financial amounts or usage by other people in the ordinary menu. */
    public function status(User $user): array
    {
        try {
            $organization = $this->organization($user);
            $period = AiBudgetPeriod::query()->where($this->ledger->period())->first();
            $used = (int) $period?->spent_cost_microusd + (int) $period?->reserved_cost_microusd;
            $quota = $this->ledger->quota($organization, (int) $user->id);
            $headroom = $this->ledger->limit() - $used;
            $reason = match (true) {
                $headroom < AssistantAiGateway::maximum('intent') => 'budget',
                ! (new AssistantAiGateway('intent', $this->ledger))->isConfigured() => 'unavailable',
                ! $quota['remaining'] => 'limit',
                default => null,
            };

            return [
                'available' => $reason === null, 'reason' => $reason, 'remaining' => $quota['remaining'],
                'drafts_remaining' => $quota['drafts_remaining'],
                'drafts_available' => $reason === null && $quota['drafts_remaining'] > 0
                    && $headroom >= AssistantAiGateway::maximum('draft') && $this->ledger->level($used) !== 'paused',
            ];
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'unavailable', 'remaining' => 0,
                'drafts_remaining' => 0, 'drafts_available' => false];
        }
    }

    /** Caller must verify both the ADMIN role and costs topic. */
    public function budget(User $user): array
    {
        return $this->ledger->summary($this->organization($user));
    }

    public function run(
        User $user, string $kind, string $requestId, string $instructions, array $input, array $schema,
    ): array {
        try {
            $organization = $this->organization($user);
            $gateway = new AssistantAiGateway($kind, $this->ledger);
            if (trim($requestId) === '' || strlen($requestId) > 128
                || ($schema['type'] ?? null) !== 'object' || ($schema['additionalProperties'] ?? null) !== false) {
                throw new AiGatewayException('AI_INVALID_REQUEST', 'Invalid assistant request.', noExecution: true);
            }
            // Both stages of one turn share this opaque fingerprint. No prompts,
            // input facts, schema, request IDs or replies are retained.
            $key = hash('sha256', implode('|', ['assistant-v2', config('app.env'), $organization, $user->id, $requestId]));
            $result = $gateway->respond(new AiGatewayRequest(
                organizationId: $organization,
                requestedByUserId: (int) $user->id,
                feature: 'assistant_'.$kind,
                idempotencyKey: $key,
                instructions: $instructions,
                input: $input,
                schemaName: 'kps_assistant_'.$kind,
                schema: $schema,
                maxOutputTokens: AssistantAiGateway::MAX_OUTPUT[$kind],
            ));

            if (! $this->matches($result->result, $schema)) {
                $gateway->rejectCompletedResult($result->usageRecordId, 'AI_INVALID_SCHEMA');
                throw new AiGatewayException('AI_INVALID_SCHEMA', 'Invalid assistant result.');
            }

            return $result->result;
        } catch (Throwable $e) {
            // Drop exception chains and never propagate provider data or SQL.
            $code = $e instanceof AiGatewayException ? $e->errorCode : 'AI_UNAVAILABLE';
            throw new AiGatewayException($code, 'Assistant unavailable.', noExecution: $e instanceof AiGatewayException && $e->noExecution);
        }
    }

    /** Both stages return a flat object of required, server-approved choices. */
    private function matches(array $answer, array $schema): bool
    {
        $fields = $schema['properties'] ?? [];
        if (! $fields || array_diff_key($answer, $fields) || array_diff_key($fields, $answer)) {
            return false;
        }
        foreach ($answer as $name => $choice) {
            if (! is_string($choice) || ! in_array($choice, $fields[$name]['enum'] ?? [], true)) {
                return false;
            }
        }

        return true;
    }
}
