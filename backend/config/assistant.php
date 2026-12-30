<?php

return [
    // Staging preview only. This flag can turn it off, never enable production.
    'enabled' => env('KPS_ASSISTANT_ENABLED', true),
    'users' => array_filter(array_map('trim', explode(',', (string) env('KPS_ASSISTANT_USER_IDS', '*')))),
    'disabled' => array_filter(array_map('trim', explode(',', (string) env('KPS_ASSISTANT_DISABLED_TOPICS', '')))),

    // No inheritance from the V1 wildcard. A template grant never grants a source.
    'v2' => [
        'enabled' => env('KPS_ASSISTANT_V2_ENABLED', false),
        'users' => env('KPS_ASSISTANT_V2_USER_IDS', ''),
        'intent' => env('KPS_ASSISTANT_V2_INTENT_IDS', ''),
        'meeting' => env('KPS_ASSISTANT_V2_MEETING_IDS', ''),
        'tasks' => env('KPS_ASSISTANT_V2_TASK_IDS', ''),
        'reminder' => env('KPS_ASSISTANT_V2_REMINDER_IDS', ''),
    ],
];
