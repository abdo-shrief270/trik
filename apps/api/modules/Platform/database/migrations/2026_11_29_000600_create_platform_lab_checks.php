<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * System Lab checks (#438): a set of journeys run in order in one lab environment. `state` is where the check is
 * (journey, step, what it has learnt: order ids, the template's message id); `results` is the report. Runs a check
 * sends are normal lab runs, linked by `check_id`. Staff only, no RLS, like the other platform_lab_* tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_lab_checks (
                id uuid primary key,
                environment_id uuid not null references platform_lab_environments (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                status varchar(12) not null,
                trigger varchar(20) not null default 'manual',
                started_by uuid references users (id) on delete set null,
                journeys jsonb not null,
                state jsonb not null default '{}'::jsonb,
                results jsonb not null default '[]'::jsonb,
                ticks integer not null default 0,
                started_at timestamptz,
                finished_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index platform_lab_checks_recent_idx on platform_lab_checks (created_at desc, id desc)');
        // one running check per environment: journeys share the lab customer and "the last message"
        DB::statement("create unique index platform_lab_checks_one_running on platform_lab_checks (environment_id) where status in ('queued', 'running')");
        DB::statement('alter table platform_lab_runs add column check_id uuid references platform_lab_checks (id) on delete cascade');
        DB::statement('create index platform_lab_runs_check_idx on platform_lab_runs (check_id) where check_id is not null');
    }

    public function down(): void
    {
        DB::statement('alter table platform_lab_runs drop column if exists check_id');
        DB::statement('drop table if exists platform_lab_checks');
    }
};
