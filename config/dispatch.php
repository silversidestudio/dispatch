<?php

$sendGridWarmupStages = collect(explode(',', (string) env('DISPATCH_SENDGRID_WARMUP_STAGES', '0:50,7:100,14:250,21:500,28:1000,38:2000,49:3000,60:5000,72:7500,84:10000')))
    ->map(function (string $stage) {
        $parts = array_map('trim', explode(':', $stage, 2));
        if (count($parts) !== 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1])) {
            return null;
        }

        return ['day' => max(0, (int) $parts[0]), 'daily_limit' => max(1, (int) $parts[1])];
    })
    ->filter()
    ->sortBy('day')
    ->unique('day')
    ->values()
    ->all();

return [
    'provider' => env('DISPATCH_DELIVERY_PROVIDER', 'simulation'),
    'max_recipients' => max(1, (int) env('DISPATCH_MAX_CAMPAIGN_RECIPIENTS', 65000)), 'retry_seconds' => 30,
    'sendgrid_warmup' => [
        'health' => [
            'window_days' => max(3, (int) env('DISPATCH_SENDGRID_HEALTH_WINDOW_DAYS', 7)),
            'minimum_recipients' => max(1, (int) env('DISPATCH_SENDGRID_HEALTH_MIN_RECIPIENTS', 50)),
            'minimum_active_days' => max(1, (int) env('DISPATCH_SENDGRID_HEALTH_MIN_ACTIVE_DAYS', 3)),
            'hold_minimum_recipients' => max(20, (int) env('DISPATCH_SENDGRID_HEALTH_HOLD_MIN_RECIPIENTS', 100)),
            'recipient_access_percent' => max(0, (float) env('DISPATCH_SENDGRID_HEALTH_RECIPIENT_ACCESS_PERCENT', 5)),
            'bounce_percent' => max(0, (float) env('DISPATCH_SENDGRID_HEALTH_BOUNCE_PERCENT', 2)),
            'complaint_percent' => max(0, (float) env('DISPATCH_SENDGRID_HEALTH_COMPLAINT_PERCENT', 0.1)),
            'deferred_percent' => max(0, (float) env('DISPATCH_SENDGRID_HEALTH_DEFERRED_PERCENT', 5)),
            'blocked_percent' => max(0, (float) env('DISPATCH_SENDGRID_HEALTH_BLOCKED_PERCENT', 2)),
        ],
        'maximum_daily_limit' => max(1, (int) env('DISPATCH_SENDGRID_WARMUP_MAX_DAILY_LIMIT', 20000)),
        'stages' => $sendGridWarmupStages ?: [['day' => 0, 'daily_limit' => 50]],
    ],
    'campaign_queue' => [
        'snapshot_batch_size' => (int) env('DISPATCH_CAMPAIGN_SNAPSHOT_BATCH_SIZE', 250),
        'enqueue_batch_size' => (int) env('DISPATCH_CAMPAIGN_ENQUEUE_BATCH_SIZE', 1000),
        'reservation_minutes' => (int) env('DISPATCH_CAMPAIGN_QUEUE_RESERVATION_MINUTES', 10),
        'pacing_interval_hours' => min(168, max(1, (int) env('DISPATCH_CAMPAIGN_PACING_INTERVAL_HOURS', 7))),
    ],
    'import_max_rows' => (int) env('DISPATCH_IMPORT_MAX_ROWS', env('DISPATCH_CONTACT_IMPORT_MAX_ROWS', 25000)),
    'contact_import' => ['chunk_size' => 250],
    'suppression_import' => ['chunk_size' => 250],
    'sendgrid' => [
        'enabled' => (bool) env('SENDGRID_ENABLED', false), 'live_enabled' => (bool) env('SENDGRID_LIVE_SENDING_ENABLED', false),
        'per_minute' => (int) env('SENDGRID_REQUESTS_PER_MINUTE', 60), 'timeout' => 15, 'max_attempts' => 5,
        'signature_tolerance' => 300, 'identity_max_age_days' => (int) env('DISPATCH_SENDGRID_IDENTITY_MAX_AGE_DAYS', 90),
    ],
    'smtp' => [
        'enabled' => (bool) env('DISPATCH_SMTP_ENABLED', false),
        'live_enabled' => (bool) env('DISPATCH_SMTP_LIVE_SENDING_ENABLED', false),
        'host' => env('DISPATCH_SMTP_HOST'),
        'port' => (int) env('DISPATCH_SMTP_PORT', 587),
        'scheme' => env('DISPATCH_SMTP_SCHEME', 'smtp'),
        'username' => env('DISPATCH_SMTP_USERNAME'),
        'password' => env('DISPATCH_SMTP_PASSWORD'),
        'timeout' => (int) env('DISPATCH_SMTP_TIMEOUT', 15),
        'per_minute' => (int) env('DISPATCH_SMTP_REQUESTS_PER_MINUTE', 30),
        'organisation_ids' => array_values(array_filter(array_map('trim', explode(',', env('DISPATCH_SMTP_ORGANISATION_IDS', ''))))),
        'allowed_senders' => array_values(array_filter(array_map('strtolower', array_map('trim', explode(',', env('DISPATCH_SMTP_ALLOWED_SENDERS', '')))))),
        'feedback_enabled' => (bool) env('DISPATCH_SMTP_FEEDBACK_ENABLED', false),
        'webhook_secret' => env('DISPATCH_SMTP_WEBHOOK_SECRET'),
        'signature_tolerance' => (int) env('DISPATCH_SMTP_SIGNATURE_TOLERANCE', 300),
    ],
    'bi' => [
        'enabled' => (bool) env('DISPATCH_BI_ENABLED', false),
        'url' => rtrim((string) env('DISPATCH_BI_URL', ''), '/'),
        'token' => env('DISPATCH_BI_TOKEN'),
        'connect_timeout' => (int) env('DISPATCH_BI_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('DISPATCH_BI_TIMEOUT', 10),
        'per_minute' => (int) env('DISPATCH_BI_REQUESTS_PER_MINUTE', 60),
        'organisation_ids' => array_values(array_filter(array_map('trim', explode(',', env('DISPATCH_BI_ORGANISATION_IDS', ''))))),
        'endpoints' => [
            'lists' => env('DISPATCH_BI_LISTS_PATH'),
            'list_snapshot' => env('DISPATCH_BI_LIST_SNAPSHOT_PATH'),
            'eligibility' => env('DISPATCH_BI_ELIGIBILITY_PATH'),
            'delivery_feedback' => env('DISPATCH_BI_DELIVERY_FEEDBACK_PATH'),
            'suppressions' => env('DISPATCH_BI_SUPPRESSIONS_PATH', '/api/v1/suppressions'),
            'changes' => env('DISPATCH_BI_CHANGES_PATH'),
        ],
    ],
    'pilot' => [
        'enabled' => (bool) env('DISPATCH_PILOT_ENABLED', true),
        'daily_limit' => (int) env('DISPATCH_PILOT_DAILY_LIMIT', 25),
        'recipient_allowlist_enabled' => (bool) env('DISPATCH_PILOT_RECIPIENT_ALLOWLIST_ENABLED', true),
        'recipients' => array_values(array_filter(array_map('trim', explode(',', env('DISPATCH_PILOT_RECIPIENTS', ''))))),
        'organisation_ids' => array_values(array_filter(array_map('trim', explode(',', env('DISPATCH_PILOT_ORGANISATION_IDS', ''))))),
    ],
    'retention' => ['webhook_days' => (int) env('DISPATCH_WEBHOOK_RETENTION_DAYS', 14), 'engagement_days' => (int) env('DISPATCH_ENGAGEMENT_RETENTION_DAYS', 90)],
];
