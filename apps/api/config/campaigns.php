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
];
