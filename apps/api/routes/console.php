<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:10')->onOneServer();
// Failed jobs are kept 14 days (the Health page replays them): without this the table only grows, and one bad job
// type once filled it with millions of rows.
Schedule::command('queue:prune-failed --hours=336')->dailyAt('03:20')->onOneServer();
