<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saved views of the orders list and the confirmation board, as inbox_saved_views: somebody's own, or shared with the
 * workspace. A few rows per workspace, read by its unique index. A new table: the release before never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign key locks `workspaces` briefly: never queue the live release behind it
        DB::statement(<<<'SQL'
            create table orders_saved_views (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                kind varchar(10) not null check (kind in ('orders', 'board')),
                name varchar(60) not null,
                filters jsonb not null default '{}',
                shared boolean not null default false,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index orders_saved_views_name_idx on orders_saved_views (workspace_id, kind, user_id, lower(name))');
        RowLevelSecurity::enable('orders_saved_views');
    }

    public function down(): void
    {
        Schema::dropIfExists('orders_saved_views');
    }
};
