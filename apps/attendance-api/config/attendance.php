<?php

// SIG Workforce settings. Values come from the Compose environment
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

    // Wallet credential offers created by this app (HR "Issue credential", officer self-service).
    'credential' => [
        'certify_internal_url' => rtrim(env('CERTIFY_INTERNAL_URL', 'http://certify:8090/v1/certify'), '/'),
        'config_id' => env('SIG_CREDENTIAL_CONFIG_ID', 'SIGEmployeeCredential_sd_jwt_dev'),
        'offer_ttl' => (int) env('ATTENDANCE_OFFER_TTL', 300),
        // Claim defaults for employees whose source has no organisation or division.
        'default_organisation' => env('ATTENDANCE_DEFAULT_ORGANISATION', 'Solomon Islands Government'),
        // Officers may request their own credential offer after signing in.
        'self_service' => filter_var(env('ATTENDANCE_CREDENTIAL_SELF_SERVICE', true), FILTER_VALIDATE_BOOL),
    ],

    // Printed QR cards (docs/qr-card-face-check-and-offline-kiosk.md): days a card stays valid.
    'card' => [
        'validity_days' => (int) env('ATTENDANCE_CARD_VALIDITY_DAYS', 730),
    ],

    // Internal face service (apps/face-service): face templates and the server's face check.
    // Web clock-in and clock-out with a photo (1.1.25, docs/web-clock-and-location.md). Every web
    // clock-in records where it came from, as the server sees the address: on site (the office and
    // provincial networks), remote (the VPN pool, allowed and marked "Remote") or unknown. CIDR,
    // comma separated; until the ranges are known every web clock-in is "unknown network".
    'web_clock' => [
        'enabled' => filter_var(env('ATTENDANCE_WEB_CLOCK', false), FILTER_VALIDATE_BOOL),
        'onsite_networks' => array_values(array_filter(array_map('trim', explode(',', (string) env('ATTENDANCE_WEB_CLOCK_ONSITE_NETWORKS', ''))))),
        'remote_networks' => array_values(array_filter(array_map('trim', explode(',', (string) env('ATTENDANCE_WEB_CLOCK_REMOTE_NETWORKS', ''))))),
        // Site recorded with web clock-ins; null: the first active site.
        'site_id' => env('ATTENDANCE_WEB_CLOCK_SITE_ID') ? (int) env('ATTENDANCE_WEB_CLOCK_SITE_ID') : null,
        // The head-turn prompt (left or right) at each web clock-in.
        'prompt' => filter_var(env('ATTENDANCE_WEB_CLOCK_PROMPT', true), FILTER_VALIDATE_BOOL),
        // Web clock-in photos are cleared after this many days (decided: 90).
        'photo_days' => (int) env('ATTENDANCE_WEB_CLOCK_PHOTO_DAYS', 90),
        // Reminder to clock out, minutes before the schedule ends (0: off). Sent by
        // attendance:clockout-reminders (./uat.sh reminders, every 5 minutes).
        'reminder_minutes' => (int) env('ATTENDANCE_CLOCKOUT_REMINDER_MINUTES', 15),
    ],

    // "Get SIG Identity" (1.1.23): the SIG Identity APK and wallet.json, from a SIG Workforce update.
    'wallet' => [
        'dir' => env('ATTENDANCE_WALLET_DIR', '/var/www/wallet'),
    ],

    'face' => [
        'url' => env('FACE_SERVICE_URL'),
    ],

    // Annual leave on the published workflow (Administration → Workflows). off: the supervisor and HR
    // steps, as before. check: the same, and record who the workflow would have asked. on: the workflow
    // decides. Requests already on a workflow finish on it whatever this says. Anything else means off.
    'leave_workflow' => env('ATTENDANCE_LEAVE_WORKFLOW') ?: (in_array(env('APP_ENV'), ['local', 'testing'], true) ? 'on' : 'off'),

    // Self-registration: officers request an account, HR or an administrator approves it.
    'self_registration' => filter_var(env('ATTENDANCE_SELF_REGISTRATION', true), FILTER_VALIDATE_BOOL),

    // Microsoft Entra ID. Enabled when tenant, client ID and secret are set.
    // App registration: redirect URI = redirect_uri below (Web platform);
    // Microsoft Graph application permission User.Read.All (+ GroupMember.Read.All
    // with a sync group), admin consented; delegated openid/profile/email.
    // Email copies of bell notifications, sent with Microsoft Graph (sendMail) from one
    // Microsoft 365 mailbox. App registration: Graph application permission Mail.Send, admin
    // consented, limited to the sender mailbox (Exchange RBAC for Applications or an
    // application access policy). Defaults to the Entra ID app below when not set.
    // driver: off (default) | log (write to the log, send nothing) | graph.
    'mail' => [
        'driver' => env('ATTENDANCE_MAIL_DRIVER') ?: 'off',
        'test_to' => trim((string) env('ATTENDANCE_MAIL_TEST_TO', '')),
        'sender' => env('ATTENDANCE_MAIL_SENDER') ?: null,
        'tenant_id' => env('ATTENDANCE_MAIL_TENANT_ID') ?: env('ENTRA_TENANT_ID'),
        'client_id' => env('ATTENDANCE_MAIL_CLIENT_ID') ?: env('ENTRA_CLIENT_ID'),
        'client_secret' => env('ATTENDANCE_MAIL_CLIENT_SECRET') ?: env('ENTRA_CLIENT_SECRET'),
        'authority' => rtrim(env('ENTRA_AUTHORITY', 'https://login.microsoftonline.com'), '/'),
        'graph_url' => rtrim(env('ENTRA_GRAPH_URL', 'https://graph.microsoft.com/v1.0'), '/'),
        // Links in emails point here.
        'portal_url' => rtrim(env('ATTENDANCE_PORTAL_URL', 'https://trust-attendance.support-si.quest/attendance'), '/'),
    ],

    // Approved leave in the employee's own Outlook calendar (all day, shown as Out of office),
    // removed again when the leave is cancelled. Same app as email (attendance.mail), with the
    // Graph application permission Calendars.ReadWrite limited to staff mailboxes.
    // driver: off (default) | graph. domains: only addresses on these domains are used as
    // Microsoft 365 mailboxes (comma-separated, e.g. "sig.gov.sb,mof.gov.sb"); empty = any.
    'calendar' => [
        'pilot' => array_values(array_unique(array_filter(array_map('trim', explode(',', (string) env('ATTENDANCE_OUTLOOK_PILOT', ''))), 'strlen'))),
        'driver' => env('ATTENDANCE_CALENDAR_DRIVER') ?: 'off',
        'domains' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('ATTENDANCE_CALENDAR_DOMAINS', '')))))),
        // Windows time zone name Outlook uses for Solomon Islands time (UTC+11).
        'time_zone' => 'Central Pacific Standard Time',
    ],

    'entra' => [
        'tenant_id' => env('ENTRA_TENANT_ID'),
        'client_id' => env('ENTRA_CLIENT_ID'),
        'client_secret' => env('ENTRA_CLIENT_SECRET'),
        'redirect_uri' => env('ENTRA_REDIRECT_URI', 'https://localhost:9443/attendance/api/v1/auth/entra/callback'),
        'authority' => rtrim(env('ENTRA_AUTHORITY', 'https://login.microsoftonline.com'), '/'),
        'graph_url' => rtrim(env('ENTRA_GRAPH_URL', 'https://graph.microsoft.com/v1.0'), '/'),
        // Only members of this group are synchronised (recommended). Empty = whole tenant.
        'sync_group_id' => env('ENTRA_SYNC_GROUP_ID'),
        // Graph user property that holds the SIG employee number.
        'employee_id_attribute' => env('ENTRA_EMPLOYEE_ID_ATTRIBUTE', 'employeeId'),
        // Create an officer account on first Microsoft sign-in when the person is an employee.
        'auto_provision' => filter_var(env('ENTRA_AUTO_PROVISION', true), FILTER_VALIDATE_BOOL),
        // Officer accounts of people who are someone's manager in Entra ID become supervisor
        // accounts (they see and approve for the people who report to them).
        'managers_supervise' => filter_var(env('ENTRA_MANAGERS_SUPERVISE', true), FILTER_VALIDATE_BOOL),
        // Windows sign-ins as a secondary clock-in and clock-out (on days without a kiosk record),
        // from the Entra ID sign-in log: needs Entra ID P1 and the AuditLog.Read.All application
        // permission. Off until the office networks are set: the public addresses (CIDR, comma
        // separated) that office computers reach Microsoft from. Other sign-ins are not stored.
        'signin_networks' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENTRA_SIGNIN_NETWORKS', ''))))),
        // Entra ID applications that count: "Windows Sign In" (sign-in at a Windows computer).
        'signin_app_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENTRA_SIGNIN_APP_IDS', '38aa3b87-a06d-4817-b275-7a316988d93b'))))),
        // First run: read this many days back (Entra ID keeps sign-ins for 30 days with P1).
        'signin_lookback_days' => (int) env('ENTRA_SIGNIN_LOOKBACK_DAYS', 7),
    ],

    // Summary report bands (Good / Watch / Concern). Rates in percent. Higher is better for
    // attendance and hours (good: at least "good"; watch: at least "watch"); lower is better for
    // the others (good: at most "good"; watch: at most "watch"). Unexplained absence in days per
    // quarter (63 working days), scaled to the period.
    'performance' => [
        'attendance_rate' => ['good' => 95, 'watch' => 90],
        'unexplained_per_quarter' => ['good' => 0, 'watch' => 2],
        'late_rate' => ['good' => 5, 'watch' => 15],
        'hours_rate' => ['good' => 95, 'watch' => 85],
        'no_clock_out_rate' => ['good' => 5], // above it: Watch, never Concern
    ],

    // Development seed data. Real deployments provision terminals and accounts.
    'seed' => [
        'admin_password' => env('ATTENDANCE_ADMIN_PASSWORD'),
        'demo_password' => env('ATTENDANCE_DEMO_PASSWORD'),
        'dev_terminal_token' => env('ATTENDANCE_DEV_TERMINAL_TOKEN'),
    ],
];
