<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Statuses that came before their message's own outcome (`provider_message_id`) was stored: WebhookBatchProcessor puts
 * them here instead of losing them, ApplyEarlyStatuses applies and deletes them seconds later. Nearly always empty and a
 * row lives for minutes, so it is not partitioned; vacuumed by the number of dead rows, not by a share of the table.
 * Without a unique key: the same status twice is two rows that are applied together, and nobody waits for anybody.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock workspaces and whatsapp_numbers briefly
        DB::statement(<<<'SQL'
            create table whatsapp_early_statuses (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                id uuid not null,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                provider_message_id varchar(255) not null,
                statuses jsonb not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, id)
            ) with (autovacuum_vacuum_scale_factor = 0, autovacuum_vacuum_threshold = 5000)
            SQL);
        RowLevelSecurity::enable('whatsapp_early_statuses');
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_early_statuses');
    }
};
