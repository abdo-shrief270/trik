<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The daily digest (#226) and scheduled reports (#227). New tables only, on the workspace's shard, under row-level
 * security; user ids are the catalog's (no foreign key across databases).
 *
 *  - analytics_digest_preferences: a member's choice (no row: owners and admins get it, others don't).
 *  - analytics_digest_runs: one row per workspace and local day once its digest went out (or had nothing to say), so
 *    the tick looks at each workspace once a day.
 *  - analytics_digest_sends: one row per workspace, day and member: a digest is sent once, whatever retries.
 *  - analytics_report_schedules: a report emailed weekly or monthly to members, with when it runs next.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table analytics_digest_preferences (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                enabled boolean not null,
                updated_at timestamptz,
                primary key (workspace_id, user_id)
            )
            SQL);
        RowLevelSecurity::enable('analytics_digest_preferences');

        DB::statement(<<<'SQL'
            create table analytics_digest_runs (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                day date not null,
                recipients integer not null default 0,
                created_at timestamptz not null default now(),
                primary key (workspace_id, day)
            )
            SQL);
        RowLevelSecurity::enable('analytics_digest_runs');

        DB::statement(<<<'SQL'
            create table analytics_digest_sends (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                day date not null,
                user_id uuid not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, day, user_id)
            )
            SQL);
        RowLevelSecurity::enable('analytics_digest_sends');

        DB::statement(<<<'SQL'
            create table analytics_report_schedules (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                report varchar(16) not null check (report in ('dashboard', 'funnel', 'agents', 'campaigns', 'costs')),
                frequency varchar(8) not null check (frequency in ('weekly', 'monthly')),
                recipients jsonb not null default '[]',
                enabled boolean not null default true,
                next_run_at timestamptz not null,
                last_sent_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index analytics_report_schedules_due on analytics_report_schedules (next_run_at) where enabled');
        DB::statement('create index analytics_report_schedules_workspace on analytics_report_schedules (workspace_id, created_at)');
        RowLevelSecurity::enable('analytics_report_schedules');
    }

    public function down(): void
    {
        foreach (['analytics_report_schedules', 'analytics_digest_sends', 'analytics_digest_runs', 'analytics_digest_preferences'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
