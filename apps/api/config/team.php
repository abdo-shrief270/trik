<?php

declare(strict_types=1);

return [
    // Agent activity (#280): days of sign-in and active time kept per agent. `team:tick --prune` (daily) drops older days.
    'activity_retention_days' => (int) env('TEAM_ACTIVITY_RETENTION_DAYS', 180),
];
