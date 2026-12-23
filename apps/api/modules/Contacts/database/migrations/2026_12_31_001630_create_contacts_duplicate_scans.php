<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a workspace's customers were last scanned for duplicates (W63), and how many there were: a scan that finds
 * nothing leaves no other trace. One row per workspace, numbers only. A new table: the release before never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly: never queue the live release behind them
        DB::statement(<<<'SQL'
            create table contacts_duplicate_scans (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                scanned_at timestamptz not null,
                customers integer not null
            )
            SQL);
        RowLevelSecurity::enable('contacts_duplicate_scans');
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts_duplicate_scans');
    }
};
