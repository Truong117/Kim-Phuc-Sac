<?php

namespace App\Services\Assistant;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;

/** Only opaque, session-bound tickets cross the confirmation and copy boundaries. */
final class AssistantDrafts
{
    public function preview(User $user, array $input): array
    {
        $selection = $this->selection($input);
        $source = $this->source($user, $selection);

        return [
            'facts' => $source['facts'],
            ...$this->issue($user, 'preview', $selection, $source['fingerprint']),
        ];
    }

    public function generate(User $user, string $token, string $requestId): array
    {
        $ticket = $this->ticket($user, 'preview', $token);
        $source = $this->recheck($user, $ticket);
        $writer = app(AssistantDraftWriter::class);
        $lines = $writer->compose($user, $requestId, $ticket['selection'], $source);
        // Neither the provider response nor the original preview proves current access.
        $this->recheck($user, $ticket);

        return [
            'lines' => $lines,
            ...$this->issue($user, 'copy', $ticket['selection'], $ticket['fingerprint']),
        ];
    }

    public function verify(User $user, string $token): void
    {
        $this->recheck($user, $this->ticket($user, 'copy', $token));
    }

    private function selection(array $input): array
    {
        $rules = ['type' => 'required|string|in:meeting,tasks,reminder'] + match ($input['type'] ?? null) {
            'meeting' => ['cutoff' => 'sometimes|boolean'],
            'tasks' => ['tasks' => 'required|array|list|min:1|max:15', 'tasks.*' => 'integer|min:1|distinct'],
            'reminder' => [
                'window' => 'required|string|in:today,upcoming',
                'customer' => 'required|integer|min:1',
                'tone' => 'required|string|in:formal,friendly',
            ],
            default => [],
        };
        abort_if(array_diff(array_keys($input), array_keys($rules)) || array_key_exists('tasks.*', $input), 422);
        $selection = Validator::make($input, $rules)->validate();
        if ($selection['type'] === 'tasks') {
            $selection['tasks'] = array_map('intval', $selection['tasks']);
        }

        return $selection;
    }

    private function source(User $user, array $selection): array
    {
        // Resolve authorization services anew, including after the remote call.
        $viewer = $user->fresh();
        $pilot = app(AssistantPilot::class);
        abort_unless($viewer, 403);
        $menu = $pilot->draftMenu($viewer, $selection['type']);
        $source = app(AssistantDraftSource::class)->read($viewer, $menu, $selection);
        $source['fingerprint'] = hash('sha256', json_encode([
            $pilot->scope($viewer), $source['version'], $source['facts'],
        ], JSON_THROW_ON_ERROR));

        return $source;
    }

    private function recheck(User $user, array $ticket): array
    {
        abort_if(now()->timestamp >= $ticket['expires'], 409);
        $source = $this->source($user, $ticket['selection']);
        abort_unless(hash_equals($ticket['fingerprint'], $source['fingerprint']), 409);

        return $source;
    }

    private function key(User $user, string $purpose, string $token): string
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token), 409);
        $session = request()->hasSession() ? request()->session()->getId() : '';
        $binding = [$user->getKey(), $session, $purpose, $token];

        return 'assistant:ticket:'.hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));
    }

    private function issue(User $user, string $purpose, array $selection, string $fingerprint): array
    {
        // Persist only encrypted selectors and a digest, never the question, facts or draft.
        $token = bin2hex(random_bytes(32));
        $expires = now()->addMinutes(15);
        $value = Crypt::encryptString(json_encode([
            'selection' => $selection, 'fingerprint' => $fingerprint, 'expires' => $expires->timestamp,
        ], JSON_THROW_ON_ERROR));
        abort_unless(Cache::put($this->key($user, $purpose, $token), $value, $expires), 503);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String()];
    }

    private function ticket(User $user, string $purpose, string $token): array
    {
        $key = $this->key($user, $purpose, $token);
        $value = Cache::get($key);
        abort_unless(is_string($value), 409);
        if ($purpose === 'preview') {
            // Atomic even for simultaneous confirmation requests with different request IDs.
            abort_unless(Cache::add($key.':used', true, 900), 409);
            Cache::forget($key);
        }

        return json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR);
    }
}
