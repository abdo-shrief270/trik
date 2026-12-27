<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jobs between the commit of what they belong to and the queue (App\Support\Queue\StoredJobs): a message's sending is a row here
 * for a moment, and only what a killed process left stays. `line`: the line of jobs it belongs to (Turns). Nearly always empty, so it is
 * vacuumed by the number of dead rows. The release before doesn't know it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign key locks workspaces briefly
        DB::statement(<<<'SQL'
            create table queue_stored_jobs (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                id uuid not null,
                line varchar(200),
                jobs text not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, id)
            ) with (autovacuum_vacuum_scale_factor = 0, autovacuum_vacuum_threshold = 5000)
            SQL);
        RowLevelSecurity::enable('queue_stored_jobs');
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_stored_jobs');
    }
};
