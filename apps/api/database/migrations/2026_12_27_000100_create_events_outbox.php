<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The transactional outbox (#29, ADR 0006), on each workspace's shard (no transaction spans two databases):
 *  - events_outbox: one row per contract event (packages/contracts/events), written in the same transaction as the
 *    change it describes (App\Support\Events\Outbox\Outbox). `seq` orders them; the relay (trik:outbox:relay) publishes
 *    unpublished rows in `seq` order per workspace and stamps `published_at`. Published rows are pruned after
 *    `trik.outbox.retention_days`. Two partial indexes keep the relay's and the pruner's scans small.
 *  - events_consumed: what each consumer already handled (consumer, event_id), so a redelivered event is skipped
 *    (App\Support\Events\Outbox\ConsumedEvents). Pruned with the outbox.
 * New, empty tables: safe while the previous release serves (nothing writes them until the `outbox` flag is on).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table events_outbox (
                seq bigint generated always as identity primary key,
                event_id uuid not null unique,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                schema varchar(64) not null,
                aggregate_id varchar(64) not null,
                payload jsonb not null,
                occurred_at timestamptz not null,
                created_at timestamptz not null default now(),
                published_at timestamptz,
                attempts integer not null default 0,
                last_error varchar(1000)
            )
            SQL);
        DB::statement('create index events_outbox_pending on events_outbox (seq) where published_at is null');
        DB::statement('create index events_outbox_published on events_outbox (published_at) where published_at is not null');
        RowLevelSecurity::enable('events_outbox');

        DB::statement(<<<'SQL'
            create table events_consumed (
                consumer varchar(64) not null,
                event_id uuid not null,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                consumed_at timestamptz not null default now(),
                primary key (consumer, event_id)
            )
            SQL);
        DB::statement('create index events_consumed_at on events_consumed (consumed_at)');
        RowLevelSecurity::enable('events_consumed');
    }

    public function down(): void
    {
        Schema::dropIfExists('events_consumed');
        Schema::dropIfExists('events_outbox');
    }
};
