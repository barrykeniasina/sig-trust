<?php

// Independent of the employee sync. Missing scope must never select the entire tenant.
return [
    'local_launcher' => env('WORKFORCE_LOCAL_LAUNCHER', false),
    'tenant_id' => env('WORKFORCE_ENTRA_TENANT_ID'),
    'client_id' => env('WORKFORCE_ENTRA_CLIENT_ID'),
    'client_secret' => env('WORKFORCE_ENTRA_CLIENT_SECRET'),
    'enabled' => filter_var(env('WORKFORCE_REPORTING_ENABLED', false), FILTER_VALIDATE_BOOL),
    'demo' => filter_var(env('WORKFORCE_REPORTING_DEMO', false), FILTER_VALIDATE_BOOL),
    'interval' => max(1, (int) env('WORKFORCE_REFRESH_MINUTES', 30)),
    // One-time migration input only. Runtime membership comes from Organisation.
    'legacy_icts_groups' => array_map('trim', explode(',', (string) env('WORKFORCE_ICTS_GROUP_IDS', ''))),
    // Used only while a single unit is approved for the directory. Office holders will replace it.
    'director' => env('WORKFORCE_ICTS_DIRECTOR_ID'),
];
