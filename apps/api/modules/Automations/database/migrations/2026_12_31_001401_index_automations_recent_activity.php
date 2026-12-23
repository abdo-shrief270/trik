<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The automations list's 30-day numbers for every automation in one call (W41, `GET /v1/automations/summary`): runs and
 * steps by workspace and time, so the two grouped queries read only the window. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        // the wait for the table's lock is capped: behind a long transaction this fails (run it again) instead of queueing every query
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('create index if not exists automations_runs_recent_idx on automations_runs (workspace_id, created_at)');
        DB::statement('create index if not exists automations_run_steps_recent_idx on automations_run_steps (workspace_id, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists automations_runs_recent_idx');
        DB::statement('drop index if exists automations_run_steps_recent_idx');
    }
};
