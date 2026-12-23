<?php

declare(strict_types=1);

/*
 * The developer platform (WP24): API keys and scopes (#286), the public REST API (#284), webhooks (#285), the messaging
 * (#146) and one-time code (#287) APIs, Zapier/Make/n8n hooks (#208). Behind the `developer_api` feature
 * (FEATURE_DEVELOPER_API: none in production, all elsewhere).
 */
return [
    'queue' => env('DEVELOPER_QUEUE', 'default'),

    'keys' => [
        // Keys a workspace can have at once (live and test together; a rotated key in its overlap doesn't count).
        'per_workspace' => 20,
        // A rotated key keeps working this long, so the integration can switch without downtime.
        'rotation_overlap_hours' => 24,
        // Requests a minute: per key (unless the key sets its own, up to max_per_minute), per workspace for all its keys.
        'requests_per_minute' => (int) env('DEVELOPER_API_REQUESTS_PER_MINUTE', 120),
        'max_per_minute' => 1200,
        'workspace_requests_per_minute' => (int) env('DEVELOPER_API_WORKSPACE_REQUESTS_PER_MINUTE', 600),
        // Failed key checks a minute from one address before it is refused (429).
        'failures_per_minute' => 30,
        // Entries an IP allow-list can have (addresses or CIDR ranges).
        'max_allowlist' => 20,
    ],

    'webhooks' => [
        'subscriptions_per_workspace' => 20,
        'timeout' => 10,
        // A receiver's answer is read up to this much (only the status and 290 characters are kept).
        'max_response_bytes' => 1024 * 1024,
        // Seconds before each retry; after the last one the delivery is failed (replay it from the log).
        'backoff' => [60, 300, 1800, 7200, 21600, 43200],
        // Deliveries sent per job run (the job then continues in a fresh one).
        'per_run' => 100,
        // A subscription is switched off (and the owners emailed) once its deliveries have failed without a single
        // success for this long AND this many attempts in a row: a receiver that is down for good doesn't pile up.
        'disable_after_hours' => 72,
        'disable_after_failures' => 10,
        'retention_days' => 30,
    ],

    'messages' => [
        // Messages one key may send a minute through POST /v1/public/messages (on top of its request limit): a leaked
        // or looping key can't flood customers or the number's quality rating.
        'per_key_per_minute' => (int) env('DEVELOPER_API_MESSAGES_PER_MINUTE', 60),
    ],

    'otp' => [
        'length' => 6,
        'ttl_seconds' => 600,
        'max_attempts' => 5,
        // Codes sent to one phone (all keys of the workspace) per hour, and per key a minute.
        'per_phone_per_hour' => 5,
        'per_key_per_minute' => 30,
        // Per caller IP a minute, across every key and workspace: sending codes, and checking them.
        'per_ip_per_minute' => (int) env('DEVELOPER_OTP_PER_IP_PER_MINUTE', 30),
        'verify_per_ip_per_minute' => (int) env('DEVELOPER_OTP_VERIFY_PER_IP_PER_MINUTE', 60),
        // A new code to the same phone waits this long after the last one.
        'resend_after_seconds' => 30,
        // Rows are deleted after this many days (they hold the phone number).
        'keep_days' => 7,
    ],
];
