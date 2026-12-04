<?php

return [
    // Settings are disabled until explicitly enabled in the UI. Missing migration
    // is a no-op, so the embedded checker is safe during staged deployment.
    'scheduler_mode' => env('AI_COST_ALERTS_SCHEDULER_MODE', 'embedded'),
];
