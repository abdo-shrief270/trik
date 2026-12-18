<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Branches (#291): the places a seller serves from, each covering governorates (regions) and districts, optionally
 * with the team that answers its customers. Orders are routed to a branch by their address; new conversations go to
 * the branch's team. A shard table under row-level security; `team_id` goes to null when the team is deleted.
 * At most one fallback branch per workspace (orders no branch covers).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists team_branches (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(80) not null,
                team_id uuid references team_teams (id) on delete set null,
                regions varchar(8)[] not null default '{}',
                districts varchar(64)[] not null default '{}',
                fallback boolean not null default false,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (workspace_id, name)
            )
            SQL);
        DB::statement('create unique index if not exists team_branches_fallback_idx on team_branches (workspace_id) where fallback');
        RowLevelSecurity::enable('team_branches');
    }

    public function down(): void
    {
        Schema::dropIfExists('team_branches');
    }
};
