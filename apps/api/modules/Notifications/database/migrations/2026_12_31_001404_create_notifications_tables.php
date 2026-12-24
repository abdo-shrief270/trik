<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The per-person notifications feed (W64) and what each person wants to hear about (S1). Shard tables (the
 * workspace's shard, config/shards.php), both under row-level security. `user_id` names a catalog user without a
 * foreign key (shard tables never reference the catalog).
 *  - notifications_items: one row per person and thing that happened, ids only (no customer names or phones: the
 *    feed resolves names when it is read, so a privacy erasure leaves nothing behind here); read or not; kept 30 days.
 *  - notifications_preferences: one row per person and workspace, the choices per event and channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly: never queue the live release behind them
        DB::statement(<<<'SQL'
            create table notifications_items (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                kind varchar(16) not null check (kind in ('mention', 'assignment', 'order', 'system')),
                event varchar(40) not null,
                target_type varchar(24) check (target_type in ('conversation', 'order', 'campaign')),
                target_id uuid,
                actor_id uuid,
                data jsonb not null default '{}'::jsonb,
                read_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index notifications_items_feed_idx on notifications_items (workspace_id, user_id, id desc)');
        DB::statement('create index notifications_items_unread_idx on notifications_items (workspace_id, user_id, kind) where read_at is null');
        DB::statement('create index notifications_items_created_idx on notifications_items (created_at)');
        RowLevelSecurity::enable('notifications_items');

        DB::statement(<<<'SQL'
            create table notifications_preferences (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                settings jsonb not null default '{}'::jsonb,
                updated_at timestamptz not null default now(),
                primary key (workspace_id, user_id)
            )
            SQL);
        RowLevelSecurity::enable('notifications_preferences');
    }

    public function down(): void
    {
        DB::statement('drop table if exists notifications_preferences');
        DB::statement('drop table if exists notifications_items');
    }
};
