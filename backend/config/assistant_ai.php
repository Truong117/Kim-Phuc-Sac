<?php

return [
    // Monthly chat allowance is additional to the existing report pool.
    // An explicit overall ceiling can only lower chat's share, never reports'.
    'monthly_usd' => (float) env('KPS_ASSISTANT_AI_MONTHLY_USD', 2),
    'total_monthly_usd' => env('KPS_ASSISTANT_AI_TOTAL_MONTHLY_USD'),
];
