<?php

// Independent of the employee sync. Missing scope must never select the entire tenant.
return [
    'tenant_id' => env('WORKFORCE_ENTRA_TENANT_ID'),
    'client_id' => env('WORKFORCE_ENTRA_CLIENT_ID'),
    'client_secret' => env('WORKFORCE_ENTRA_CLIENT_SECRET'),
    'enabled' => filter_var(env('WORKFORCE_REPORTING_ENABLED', false), FILTER_VALIDATE_BOOL),
    'demo' => filter_var(env('WORKFORCE_REPORTING_DEMO', false), FILTER_VALIDATE_BOOL),
    'reviewers' => array_filter(array_map('trim', explode(',', (string) env('WORKFORCE_REVIEWER_IDS', '')))),
    'admins' => array_filter(array_map('trim', explode(',', (string) env('WORKFORCE_ADMIN_IDS', '')))),
    'interval' => max(1, (int) env('WORKFORCE_REFRESH_MINUTES', 30)),
    // One-time migration input only. Runtime membership comes from Organisation.
    'legacy_icts_groups' => array_map('trim', explode(',', (string) env('WORKFORCE_ICTS_GROUP_IDS', ''))),
    'director' => env('WORKFORCE_ICTS_DIRECTOR_ID'),
];
