<?php

declare(strict_types=1);

// Campaigns v1 (#123, #126). Defaults Abdo may change; see modules/Campaigns/README.md.
return [
    // No marketing campaign starts in these hours, nor runs into them (#126): "HH:MM-HH:MM", or "off".
    'quiet_hours' => env('CAMPAIGNS_QUIET_HOURS', '22:00-09:00'),

    // Quiet hours follow each workspace's time zone (its settings, #92); this one only when no workspace is active.
    'timezone' => env('CAMPAIGNS_TIMEZONE', 'Africa/Cairo'),

    // How far ahead a campaign can be scheduled.
    'max_schedule_days' => (int) env('CAMPAIGNS_MAX_SCHEDULE_DAYS', 30),

    // A big start (#554): an audience over what is left today or over `single_max` is written to the pending list in
    // chunks of `chunk` (one transaction each, resumable); each day's part is then queued at most `queue_chunk`
    // recipients per transaction (the workspace's broadcast lock held for one chunk only, `part_filling` meanwhile).
    // A job run works for `budget_seconds`, then runs again; a preparation older than `prepare_minutes` starts over.
    'start' => [
        'single_max' => (int) env('CAMPAIGNS_START_SINGLE_MAX', 25_000),
        'chunk' => (int) env('CAMPAIGNS_START_CHUNK', 5_000),
        'queue_chunk' => (int) env('CAMPAIGNS_START_QUEUE_CHUNK', 25_000),
        'budget_seconds' => (int) env('CAMPAIGNS_START_BUDGET_SECONDS', 40),
        'prepare_minutes' => (int) env('CAMPAIGNS_START_PREPARE_MINUTES', 60),
    ],
];
