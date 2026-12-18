<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retention settings (#294): how long a workspace keeps conversations (messages, notes), media and logs, in days. One row
 * per workspace on its shard, created on the first change; no row (or a null) keeps the data as long as the workspace
 * exists, as before. `compliance:retention` purges past these, set-based and bounded, and records its last run here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists compliance_retention (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                conversations_days integer check (conversations_days between 30 and 3650),
                media_days integer check (media_days between 7 and 3650),
                logs_days integer check (logs_days between 7 and 3650),
                updated_by uuid,
                updated_at timestamptz not null default now(),
                last_run_at timestamptz,
                last_result jsonb
            )
            SQL);
        DB::statement('create index if not exists compliance_retention_active_idx on compliance_retention (workspace_id) where conversations_days is not null or media_days is not null or logs_days is not null');
        RowLevelSecurity::enable('compliance_retention');
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_retention');
    }
};
