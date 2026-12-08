<?php

// SIG Smart Attendance settings. Values come from the Compose environment
// (project .env); the defaults are for local development only.
return [
    // Local time used for display and day boundaries. Events are stored in UTC.
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Pacific/Guadalcanal'),

    // Kiosk verification session lifetime (plan: 60 seconds, configurable).
    'session_ttl' => (int) env('ATTENDANCE_SESSION_TTL', 60),

    // A second event of the same type for the same officer inside this window is
    // treated as a duplicate and returns the existing event (ATT-02).
    'duplicate_window' => (int) env('ATTENDANCE_DUPLICATE_WINDOW', 120),

    // Version of the verification policy recorded with every result.
    'policy_version' => 'sig-att-policy-dev-1',

    'verifier' => [
        // Internal Inji Verify base URL (Compose network, never the public hostname).
        'internal_url' => rtrim(env('VERIFY_INTERNAL_URL', 'http://verify-service:8080/v1/verify'), '/'),
        // OpenID4VP client_id; Inji Verify signs the request object with this DID.
        'client_id' => env('SIG_VERIFY_DID', 'did:web:localhost%3A9443:v1:verify'),
        'timeout' => 10,
    ],

    'issuer' => [
        // Only credentials from this issuer are accepted.
        'url' => env('SIG_ISSUER_URL', 'https://localhost:9443'),
        'did' => env('SIG_ISSUER_DID', 'did:web:localhost%3A9443'),
        // Where the issuer DID document is read (internal network). Its keys are the
        // trust anchor: the credential signing key must be one of them.
        'did_document_url' => env('ISSUER_DID_DOCUMENT_URL', 'http://certify:8090/v1/certify/.well-known/did.json'),
        'vct' => env('SIG_EMPLOYEE_VCT', 'urn:sig:vct:employee-credential:dev:1'),
    ],

    // Allowed clock difference for credential and key-binding timestamps.
    'clock_skew' => 60,
    // Maximum age of the wallet's key-binding JWT.
    'kb_max_age' => 300,

    // Registry adapter source (same synthetic registry the issuer uses).
    'registry_csv' => env('ATTENDANCE_REGISTRY_CSV', '/config/employees.csv'),

    // Development seed data. Real deployments provision terminals and accounts.
    'seed' => [
        'admin_password' => env('ATTENDANCE_ADMIN_PASSWORD'),
        'demo_password' => env('ATTENDANCE_DEMO_PASSWORD'),
        'dev_terminal_token' => env('ATTENDANCE_DEV_TERMINAL_TOKEN'),
    ],
];
