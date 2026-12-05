<?php

return [
    // Operational reminders are independent from AI generation and weekly mail opt-in.
    'enabled' => (bool) env('REPORT_REMINDERS_ENABLED', false),
    'scheduler_mode' => env('REPORT_REMINDERS_SCHEDULER_MODE', 'embedded'),
    'actor_user_id' => (int) env('REPORT_REMINDERS_ACTOR_USER_ID', 0),
    'max_messages_per_tick' => 20,
];
