<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What Trik last told a store about an order, per kind (address, items, payment), as a fingerprint only: a retry or a
 * second worker doesn't repeat a note, and an address the store changed since is not overwritten (#116, #191).
 * And the cells Trik last wrote in a seller's sheet, besides the status (fingerprints too): a cell a person edited is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            create table if not exists commerce_order_writes (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                order_id uuid not null,
                what varchar(16) not null check (what in ('address', 'items', 'payment')),
                fingerprint varchar(64) not null,
                written_at timestamptz not null,
                primary key (order_id, what)
            )
        SQL);
        DB::statement('create index if not exists commerce_order_writes_store_idx on commerce_order_writes (store_id)');
        RowLevelSecurity::enable('commerce_order_writes');

        DB::statement('alter table commerce_sheet_rows add column if not exists written_cells jsonb');
    }

    public function down(): void
    {
        DB::statement('alter table commerce_sheet_rows drop column if exists written_cells');
        Schema::dropIfExists('commerce_order_writes');
    }
};
