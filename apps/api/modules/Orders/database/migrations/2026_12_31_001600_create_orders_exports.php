<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CSV exports of the orders list and the confirmation board (W3, W5), as contacts_exports (#78): who asked, the filters
 * as they were applied (until the file is built), what personal or money columns the file holds, and the file until it
 * expires. A new table: the release before never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly: never queue the live release behind them
        DB::statement(<<<'SQL'
            create table orders_exports (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                requested_by uuid not null,
                kind varchar(10) not null check (kind in ('orders', 'board')),
                status varchar(10) not null check (status in ('queued', 'running', 'ready', 'failed', 'expired')),
                filters jsonb not null default '{}',
                disk varchar(40) not null,
                path varchar(255),
                size bigint,
                rows integer,
                with_phones boolean not null default false,
                with_profit boolean not null default false,
                error varchar(255),
                ready_at timestamptz,
                expires_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index orders_exports_list_idx on orders_exports (workspace_id, created_at desc)');
        DB::statement("create index orders_exports_expiry_idx on orders_exports (expires_at) where status = 'ready'");
        RowLevelSecurity::enable('orders_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('orders_exports');
    }
};
