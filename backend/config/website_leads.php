<?php

return [
    'enabled' => (bool) env('KPS_WEBSITE_LEADS_ENABLED', false),
    'mail_enabled' => (bool) env('KPS_WEBSITE_LEADS_MAIL_ENABLED', false),
    'key_id' => env('KPS_WEBSITE_LEADS_KEY_ID'),
    'secret' => env('KPS_WEBSITE_LEADS_SECRET'),
    'source' => env('KPS_WEBSITE_LEADS_SOURCE', 'wordpress_staging'),
    'organization_code' => env('KPS_WEBSITE_LEADS_ORGANIZATION', 'KPS'),
    'default_assignee_email' => env('KPS_WEBSITE_LEADS_ASSIGNEE_EMAIL'),
    // Mandatory on non-production hosts. It is NOT accepted from a form or UI.
    'test_recipient' => env('KPS_WEBSITE_LEADS_TEST_RECIPIENT'),
    'cc_email' => 'kimphucsac@gmail.com',
    'frontend_url' => env('FRONTEND_URL'),
];
