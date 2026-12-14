<?php

declare(strict_types=1);

// Campaigns v1 (#123, #126). Defaults Abdo may change; see modules/Campaigns/README.md.
return [
    // No marketing campaign starts in these hours, nor runs into them (#126): "HH:MM-HH:MM", or "off".
    'quiet_hours' => env('CAMPAIGNS_QUIET_HOURS', '22:00-09:00'),

    // The time zone of quiet hours: workspaces have no time zone of their own yet (Egypt first).
    'timezone' => env('CAMPAIGNS_TIMEZONE', 'Africa/Cairo'),

    // How far ahead a campaign can be scheduled.
    'max_schedule_days' => (int) env('CAMPAIGNS_MAX_SCHEDULE_DAYS', 30),
];
