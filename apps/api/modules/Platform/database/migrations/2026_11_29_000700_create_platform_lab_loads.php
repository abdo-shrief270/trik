<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * System Lab load runs (#439): synthetic deliveries at a set rate, with intake latency, backlog and drain measured.
 * `series` has one point per second; `summary` the result. One load run at a time across the platform (a unique
 * index on a constant), because two would measure each other. Staff only, no RLS, like the other platform_lab_*.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_lab_loads (
                id uuid primary key,
                environment_id uuid not null references platform_lab_environments (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                status varchar(12) not null,
                started_by uuid references users (id) on delete set null,
                params jsonb not null,
                state jsonb not null default '{}'::jsonb,
                series jsonb not null default '[]'::jsonb,
                summary jsonb,
                stop_reason varchar(200),
                started_at timestamptz,
                finished_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index platform_lab_loads_recent_idx on platform_lab_loads (created_at desc, id desc)');
        DB::statement("create unique index platform_lab_loads_one_active on platform_lab_loads ((true)) where status in ('queued', 'sending', 'draining')");
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_lab_loads');
    }
};
