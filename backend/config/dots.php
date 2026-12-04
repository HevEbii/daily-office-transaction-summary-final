<?php

/*
|--------------------------------------------------------------------------
| Daily Office Transaction Summary (Project 22) settings
|--------------------------------------------------------------------------
| Every value comes from the environment so nothing environment-specific is
| hard-coded. See .env.example for the documented defaults.
*/

return [

    // Daily cutoff (local time, see APP_TIMEZONE). Transactions captured at or
    // after the cutoff belong to the next business date.
    'cutoff' => env('DOTS_CUTOFF', '17:00'),

    // How often the scheduler checks for due summaries (5, 10, 15, 20 or 30 s;
    // anything larger runs every minute).
    'tick_seconds' => (int) env('DOTS_TICK_SECONDS', 30),

    // How many past business dates the scheduler catches up automatically.
    'catch_up_days' => (int) env('DOTS_CATCH_UP_DAYS', 7),

    // Retry policy for transient failures (per stage).
    'max_attempts' => (int) env('DOTS_MAX_ATTEMPTS', 3),
    'base_backoff_seconds' => (int) env('DOTS_BASE_BACKOFF_SECONDS', 2),
    'max_backoff_seconds' => (int) env('DOTS_MAX_BACKOFF_SECONDS', 30),

    // A run with no progress for this long is treated as interrupted.
    'stale_run_minutes' => (int) env('DOTS_STALE_RUN_MINUTES', 10),

    // Simulated (fictional) recipient of the daily summary.
    'summary_recipient' => env('DOTS_SUMMARY_RECIPIENT', 'supervisor@office.example'),

    // Demo fault-injection and sample-data endpoints (/api/dev/*). Off unless enabled.
    'dev_tools' => filter_var(env('DOTS_DEV_TOOLS', false), FILTER_VALIDATE_BOOL),

    // Structured JSON-lines log (null = storage/logs/structured.log).
    'log_path' => env('DOTS_LOG_PATH'),

    // Maximum accepted JSON body size in bytes.
    'max_body_bytes' => 16 * 1024,

    // Week 16 (ISSUE-W16-007): the receiver's inbox takes a whole day's sealed summary, whose
    // exceptions list grows with the day (a deadline-peak day with 338 exceptions was over 16 KiB).
    // About 100 bytes per exception once sealed, so 256 KiB holds roughly 2,500 exceptions.
    'receiver_max_body_bytes' => (int) env('DOTS_RECEIVER_MAX_BODY_BYTES', 256 * 1024),

    // --- Week 14: security ---------------------------------------------------

    // Which surfaces this process serves. The API process serves /api; the
    // receiver process (.env.receiver) serves /receiver only (DR-13).
    'api_enabled' => filter_var(env('DOTS_API_ENABLED', true), FILTER_VALIDATE_BOOL),
    'receiver_enabled' => filter_var(env('DOTS_RECEIVER_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Plain HTTP is refused unless this is set (local debugging only, DR-10).
    'allow_http' => filter_var(env('DOTS_ALLOW_HTTP', false), FILTER_VALIDATE_BOOL),

    // Web origins allowed by CORS (comma separated). "*" is ignored.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('DOTS_ALLOWED_ORIGINS', 'http://localhost:5000'))),
        fn ($o) => $o !== '' && $o !== '*')),

    // Sign-in (DR-08).
    'session_minutes' => (int) env('DOTS_SESSION_MINUTES', 30),
    'login_max_failures' => (int) env('DOTS_LOGIN_MAX_FAILURES', 5),
    'login_lockout_minutes' => (int) env('DOTS_LOGIN_LOCKOUT_MINUTES', 15),

    // Week 16 (R-15): failed sign-ins from one client address, across all usernames. Never
    // cleared by a successful sign-in (one valid account must not reset a guessing run).
    'login_max_failures_per_client' => (int) env('DOTS_LOGIN_MAX_FAILURES_PER_CLIENT', 30),
    'login_client_window_minutes' => (int) env('DOTS_LOGIN_CLIENT_WINDOW_MINUTES', 10),

    // Week 16: background-worker signal (GET /api/health/workers). The queue is "stalled" when a
    // job has been waiting longer than this; the scheduler when its last tick is older than this
    // (or three ticks, whichever is longer).
    'workers_queue_max_age_seconds' => (int) env('DOTS_WORKERS_QUEUE_MAX_AGE_SECONDS', 60),
    'workers_scheduler_max_age_seconds' => (int) env('DOTS_WORKERS_SCHEDULER_MAX_AGE_SECONDS', 90),

    // Sealed delivery, sender side (DR-11). With no receiver_url, delivery
    // stays simulated (Week 13 log mailer). The key is never logged.
    'receiver_url' => env('DOTS_RECEIVER_URL'),
    'tls_ca' => env('DOTS_TLS_CA'),
    'delivery_key_id' => env('DOTS_DELIVERY_KEY_ID'),
    'delivery_key' => env('DOTS_DELIVERY_KEY'),
    'envelope_ttl_seconds' => (int) env('DOTS_ENVELOPE_TTL_SECONDS', 300),

    // Sealed delivery, receiver side: "id:base64,id:base64" (two during a rotation).
    'receiver_keys' => env('DOTS_RECEIVER_KEYS'),

    // Classification rules: transaction type => reporting category.
    'transaction_types' => [
        'payment' => 'Cashiering',
        'refund' => 'Cashiering',
        'document_request' => 'Records',
        'certification' => 'Records',
        'records_update' => 'Records',
        'inquiry' => 'Front Desk',
        'appointment' => 'Front Desk',
    ],

    // Types that must carry an amount.
    'monetary_types' => ['payment', 'refund'],
];
