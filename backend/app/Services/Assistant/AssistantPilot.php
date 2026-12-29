<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\KpsMembershipResolver;
use Throwable;

final class AssistantPilot
{
    private const ROLES = [
        'OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT', 'SALES_MANAGER', 'SALES_STAFF',
        'HR_MANAGER', 'DEPARTMENT_MANAGER', 'OFFICE_STAFF',
    ];

    private function listed(User $user, string $grant): bool
    {
        $list = config('assistant.v2.'.$grant);
        if (! is_string($list) || ! preg_match('/^[1-9][0-9]*(?:\s*,\s*[1-9][0-9]*){0,9}$/D', trim($list))) {
            return false;
        }

        return in_array((string) $user->id, array_map('trim', explode(',', $list)), true);
    }

    private function enrolled(User $user): bool
    {
        return app()->environment('staging', 'testing')
            && config('assistant.v2.enabled') === true && $this->listed($user, 'users');
    }

    public function allows(User $user): bool
    {
        return $this->enrolled($user) && app(AssistantAccess::class)->enabled($user)
            && (bool) array_intersect($this->roles($user), self::ROLES);
    }

    public function canUnderstand(User $user): bool
    {
        return $this->allows($user) && $this->listed($user, 'intent');
    }

    private function roles(User $user): array
    {
        return app(KpsMembershipResolver::class)->activeMembershipFor($user, ['roles'])
            ?->roles->pluck('code')->all() ?? [];
    }

    public function drafts(User $user): array
    {
        if (! $this->enrolled($user)) {
            return [];
        }

        return $this->templates($user, app(AssistantAccess::class)->menu($user), $this->roles($user));
    }

    public function draftMenu(User $user, string $template): array
    {
        abort_unless($this->enrolled($user), 403);
        $menu = app(AssistantAccess::class)->menu($user);
        abort_unless(in_array($template, $this->templates($user, $menu, $this->roles($user)), true), 403);

        return $menu;
    }

    private function templates(User $user, array $menu, array $roles): array
    {
        $has = fn (string ...$codes) => (bool) array_intersect($roles, $codes);
        $topic = fn (string $key) => in_array($key, $menu['topics'], true);
        $permissions = [
            'meeting' => $menu['organization'] && $topic('progress') && $has('OWNER', 'ADMIN', 'EXECUTIVE_ASSISTANT'),
            'tasks' => ! $has('OWNER') && ($topic('today') || $topic('overdue'))
                && $has('ADMIN', 'EXECUTIVE_ASSISTANT', 'SALES_STAFF', 'HR_MANAGER', 'DEPARTMENT_MANAGER', 'OFFICE_STAFF'),
            'reminder' => $topic('care') && $has('SALES_MANAGER', 'SALES_STAFF'),
        ];

        return array_values(array_filter(array_keys(array_filter($permissions)), fn ($type) => $this->listed($user, $type)));
    }

    /** Fresh DB snapshot for comparisons across a consent boundary or an AI call. */
    public function scope(User $user): string
    {
        abort_unless($this->enrolled($user), 403);
        $member = app(KpsMembershipResolver::class)->activeMembershipFor($user, ['roles.permissions']);
        abort_unless($member, 403);
        $permissions = [];
        foreach ($member->roles as $role) {
            $permissions[] = $role->id.'|'.$role->code;
            foreach ($role->permissions as $permission) {
                $permissions[] = $role->id.'|'.$permission->code.'|'.$permission->pivot->getRawOriginal('data_scope');
            }
        }
        sort($permissions);

        return hash('sha256', json_encode([
            $user->id, $member->id, $member->organization_id, $member->department_id, $member->location_id,
            $permissions, config('assistant.disabled'), config('website_leads.enabled'), config('crm.enabled'),
            array_map(fn ($key) => $this->listed($user, $key), ['intent', 'meeting', 'tasks', 'reminder']),
        ], JSON_THROW_ON_ERROR));
    }

    /** Evaluated only after V1 has authorized and built the menu. */
    public function describe(User $user, array $menu): ?array
    {
        if (! $this->enrolled($user)) {
            return null;
        }
        $roles = $this->roles($user);
        if (! array_intersect($roles, self::ROLES)) {
            return null;
        }
        $templates = $this->templates($user, $menu, $roles);
        $intent = $this->listed($user, 'intent');
        if (! $templates && ! $intent) {
            return null;
        }
        try {
            $ai = app(AssistantAi::class);
            $state = $ai->status($user);
            $result = [
                'enabled' => $state['available'],
                'intent' => $intent,
                'reason' => $state['reason'],
                'remaining' => $state['remaining'],
                'draftsRemaining' => $state['drafts_remaining'],
                'drafts' => $state['drafts_available'] ? $templates : [],
            ];
            if (in_array('ADMIN', $roles, true) && in_array('costs', $menu['topics'], true)) {
                $budget = $ai->budget($user);
                $result['budget'] = [
                    'period' => $budget['period'], 'spent' => $budget['spent'], 'reserved' => $budget['reserved'],
                    'limit' => $budget['limit'], 'requests' => $budget['calls'], 'errors' => $budget['errors'],
                    'avg_ms' => $budget['avg_ms'], 'level' => $budget['level'],
                ];
            }

            return $result;
        } catch (Throwable) {
            // An unavailable AI ledger must not block direct V1 lookups or expose diagnostics.
            return ['enabled' => false, 'reason' => 'unavailable', 'intent' => false, 'remaining' => 0,
                'draftsRemaining' => 0, 'drafts' => []];
        }
    }
}
