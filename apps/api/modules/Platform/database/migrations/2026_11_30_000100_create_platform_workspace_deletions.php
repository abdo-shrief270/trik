<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a workspace (#427, ADR 0013 §5): the one irreversible action, behind four eyes. One staff member requests,
 * an owner approves, and `platform:run-deletions` deletes it 24 hours later unless someone cancels it.
 *
 * A registry table (no row-level security), and deliberately without a foreign key to `workspaces`: the row is the
 * record that the workspace existed and was deleted, so it outlives it. At most one open request per workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_workspace_deletions (
                id uuid primary key,
                workspace_id uuid not null,
                workspace_name varchar(255) not null,
                status varchar(16) not null check (status in ('requested', 'scheduled', 'cancelled', 'done')),
                reason varchar(500) not null,
                requested_by uuid not null,
                requested_by_email varchar(255) not null,
                requested_at timestamptz not null,
                approved_by uuid,
                approved_by_email varchar(255),
                approved_at timestamptz,
                run_after timestamptz,
                was_suspended boolean not null default false,
                notify jsonb not null default '[]',
                cancelled_by_email varchar(255),
                cancelled_at timestamptz,
                cancel_reason varchar(500),
                done_at timestamptz
            )
            SQL);
        DB::statement("create unique index platform_workspace_deletions_open on platform_workspace_deletions (workspace_id) where status in ('requested', 'scheduled')");
        DB::statement("create index platform_workspace_deletions_due on platform_workspace_deletions (run_after) where status = 'scheduled'");
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_workspace_deletions');
    }
};
