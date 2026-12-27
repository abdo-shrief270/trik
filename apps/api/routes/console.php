<?php

use App\Support\Scheduling\Overlap;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:10')->onOneServer()->withoutOverlapping(Overlap::minutes('sanctum:prune-expired --hours=24'));
// Failed jobs are kept 14 days (the Health page replays them): without this the table only grows, and one bad job
// type once filled it with millions of rows.
Schedule::command('queue:prune-failed --hours=336')->dailyAt('03:20')->onOneServer()->withoutOverlapping(Overlap::minutes('queue:prune-failed --hours=336'));
// What a killed process stored and never queued (a reply to send): within a minute.
Schedule::command('queue:resume-stored')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('queue:resume-stored'));
// The transactional outbox (#29): publish (one minute at most behind), and keep a week of published rows.
Schedule::command('trik:outbox:relay')->everyMinute()->withoutOverlapping(Overlap::minutes('trik:outbox:relay'))->onOneServer()->runInBackground();
Schedule::command('trik:outbox:prune')->dailyAt('03:40')->onOneServer()->withoutOverlapping(Overlap::minutes('trik:outbox:prune'));
