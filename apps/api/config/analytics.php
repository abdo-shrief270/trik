<?php

return [
    // The daily digest (#226): sent at this hour of each workspace's time zone, with yesterday's numbers.
    'digest_hour' => (int) env('ANALYTICS_DIGEST_HOUR', 9),
    // Campaign results (#144): orders and replies within this many days after a recipient's message count for it.
    'attribution_days' => (int) env('ANALYTICS_ATTRIBUTION_DAYS', 7),
    // Scheduled reports (#227): at most this many a workspace.
    'max_schedules' => 20,
];
