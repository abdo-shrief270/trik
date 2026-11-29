<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * System Lab (ADR 0014), platform staff only (no RLS: no tenant ever reads these; see RowLevelSecurityTest).
 *  - platform_lab_environments  a sandbox workspace with its lab number and lab stores; `secrets` (encrypted) holds what
 *                               the Lab signs with (the number's webhook secret, the EasyOrders hook token).
 *  - platform_lab_runs          each synthetic delivery: who, what was sent (secrets left out), the answer, what to trace.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_lab_environments (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(120) not null,
                created_by uuid references users (id) on delete set null,
                secrets text not null,
                state jsonb not null default '{}'::jsonb,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);

        DB::statement(<<<'SQL'
            create table platform_lab_runs (
                id uuid primary key,
                environment_id uuid not null references platform_lab_environments (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                scenario varchar(60) not null,
                status varchar(12) not null,
                started_by uuid references users (id) on delete set null,
                request jsonb,
                response jsonb,
                refs jsonb not null default '{}'::jsonb,
                error varchar(1000),
                sent_at timestamptz,
                finished_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index platform_lab_runs_recent_idx on platform_lab_runs (created_at desc, id desc)');
        DB::statement('create index platform_lab_runs_environment_idx on platform_lab_runs (environment_id, created_at desc)');
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_lab_runs');
        DB::statement('drop table if exists platform_lab_environments');
    }
};
