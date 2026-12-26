<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The jobs a batch of deliveries set off, between its commit and the queue (Reactions): one row per batch that set off any,
 * deleted a moment later. Nearly always empty: what stays was left by a killed worker, and the next one queues it. So it
 * is vacuumed by the number of dead rows, not by a share of the table. The release before doesn't know it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign key locks workspaces briefly
        DB::statement(<<<'SQL'
            create table whatsapp_reactions (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                id uuid not null,
                number_id uuid,
                jobs text not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, id)
            ) with (autovacuum_vacuum_scale_factor = 0, autovacuum_vacuum_threshold = 5000)
            SQL);
        RowLevelSecurity::enable('whatsapp_reactions');
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_reactions');
    }
};
