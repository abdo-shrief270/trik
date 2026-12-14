<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns v1 (#123, #354): counters per broadcast, and leases for the broadcast drain.
 *
 *  - whatsapp_broadcast_stats: how many of a broadcast's sends are in each status now (queued, sent, delivered, read,
 *    failed, cancelled). Moved in the same statement or transaction as the sends themselves (SendBroadcast, the drain,
 *    status webhooks, cancel, the sweep), one row update per batch: campaign reports never count the sends table.
 *    At the Scale stage the per-message statuses move to ClickHouse (#354) and these counters stay.
 *  - whatsapp_broadcast_sends.lease_until: a drain job claims up to 200 queued sends (FOR UPDATE SKIP LOCKED) and
 *    leases them for a few minutes, so parallel drains never take the same send and a crashed one's sends come back.
 *    A nullable column with no default: a catalog-only change, whatever the table holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table whatsapp_broadcast_stats (
                broadcast_id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                queued integer not null default 0,
                sent integer not null default 0,
                delivered integer not null default 0,
                read integer not null default 0,
                failed integer not null default 0,
                cancelled integer not null default 0,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index whatsapp_broadcast_stats_workspace_idx on whatsapp_broadcast_stats (workspace_id)');
        RowLevelSecurity::enable('whatsapp_broadcast_stats');

        DB::statement('alter table whatsapp_broadcast_sends add column if not exists lease_until timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table whatsapp_broadcast_sends drop column if exists lease_until');
        Schema::dropIfExists('whatsapp_broadcast_stats');
    }
};
