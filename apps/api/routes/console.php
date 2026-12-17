<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:10')->onOneServer();
// Failed jobs are kept 14 days (the Health page replays them): without this the table only grows, and one bad job
// type once filled it with millions of rows.
Schedule::command('queue:prune-failed --hours=336')->dailyAt('03:20')->onOneServer();
// The transactional outbox (#29): publish (one minute at most behind), and keep a week of published rows.
Schedule::command('trik:outbox:relay')->everyMinute()->withoutOverlapping(10)->onOneServer()->runInBackground();
Schedule::command('trik:outbox:prune')->dailyAt('03:40')->onOneServer();
