<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flags v2, the seller's side (FLAGS.md, "What sellers get"): per workspace and person, which new features
 * someone has seen, "tell me when it's ready", "ask the owner to upgrade", and the features an owner hides from the
 * team (display only: nothing stops). On the catalog next to the membership it belongs to, with row-level security.
 *  - kind `seen`, `notify`, `upgrade`: one row per person (user_id set); `notified_at` when the notice went out;
 *  - kind `hidden`: one row per workspace (user_id null), set by an owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        // behind a long transaction on a referenced table this fails (run it again) instead of queueing every reader
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            create table if not exists workspaces_feature_marks (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid references users (id) on delete cascade,
                feature varchar(40) not null check (feature ~ '^[a-z_]{1,40}$'),
                kind varchar(16) not null check (kind in ('seen', 'notify', 'upgrade', 'hidden')),
                created_at timestamptz not null default now(),
                notified_at timestamptz,
                check ((kind = 'hidden') = (user_id is null))
            )
            SQL);
        DB::statement('create unique index if not exists workspaces_feature_marks_unique on workspaces_feature_marks (workspace_id, feature, kind, user_id) nulls not distinct');
        DB::statement("create index if not exists workspaces_feature_marks_waiting_idx on workspaces_feature_marks (id) where kind = 'notify' and notified_at is null");
        RowLevelSecurity::enable('workspaces_feature_marks');

        // the scheduler finds the "tell me" marks still waiting, before any workspace is chosen: ids and feature keys
        // only (each is then handled inside its workspace)
        DB::statement(<<<'SQL'
            create or replace function workspaces_feature_waiting(p_after uuid, p_limit integer)
            returns table (id uuid, workspace_id uuid, feature varchar)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select m.id, m.workspace_id, m.feature from workspaces_feature_marks m
                where m.kind = 'notify' and m.notified_at is null and (p_after is null or m.id > p_after)
                order by m.id limit least(greatest(p_limit, 1), 1000)
            $$
            SQL);
        DB::statement('revoke all on function workspaces_feature_waiting(uuid, integer) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function workspaces_feature_waiting(uuid, integer) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists workspaces_feature_waiting(uuid, integer)');
        DB::statement('drop table if exists workspaces_feature_marks');
    }
};
