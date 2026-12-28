<?php

return [
    // Staging preview only. This flag can turn it off, never enable production.
    'enabled' => env('KPS_ASSISTANT_ENABLED', true),
    'users' => array_filter(array_map('trim', explode(',', (string) env('KPS_ASSISTANT_USER_IDS', '*')))),
    'disabled' => array_filter(array_map('trim', explode(',', (string) env('KPS_ASSISTANT_DISABLED_TOPICS', '')))),
];
