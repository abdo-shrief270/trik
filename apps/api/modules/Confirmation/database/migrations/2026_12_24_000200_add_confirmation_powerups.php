<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confirmation power-ups (WP19):
 *  - confirmation_settings: one jsonb object per area (ladder, risk actions, deposits, checks, upsell, calls), the
 *    defaults in PHP (ConfirmationSettings::DEFAULTS), so a missing key never needs a migration;
 *  - confirmation_runs.customer_phone: a customer's text stops the ladder (#194), found set-based per webhook batch;
 *  - confirmation_calls: the call queue (#193), one row per order, claimed by one agent at a time;
 *  - confirmation_attempts: every step of the ladder with its estimated cost (#194), calls included;
 *  - confirmation_upsells: the add-on offered after Confirm and what the customer did (#188).
 * Additive only: the previous release ignores the new columns and tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table confirmation_settings
                add column if not exists ladder jsonb,
                add column if not exists risk_actions jsonb,
                add column if not exists deposits jsonb,
                add column if not exists checks jsonb,
                add column if not exists upsell jsonb,
                add column if not exists calls jsonb
            SQL);
        DB::statement('alter table confirmation_runs add column if not exists customer_phone varchar(32)');
        DB::statement("create index if not exists confirmation_runs_phone_idx on confirmation_runs (workspace_id, customer_phone) where status = 'sent'");
        DB::statement('create index if not exists confirmation_runs_message_idx on confirmation_runs (last_message_id) where last_message_id is not null');

        DB::statement(<<<'SQL'
            create table confirmation_calls (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null unique references orders_orders (id) on delete cascade,
                status varchar(16) not null check (status in ('queued', 'claimed', 'done')),
                reason varchar(32) not null,
                order_total integer not null default 0,
                risk_score smallint,
                queued_at timestamptz not null,
                due_at timestamptz not null,
                claimed_by uuid,
                claimed_until timestamptz,
                attempts smallint not null default 0,
                last_outcome varchar(16),
                callback_at timestamptz,
                closed_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create index confirmation_calls_open_idx on confirmation_calls (workspace_id, due_at) where status <> 'done'");
        DB::statement("create index confirmation_calls_claimed_idx on confirmation_calls (workspace_id, claimed_by) where status = 'claimed'");
        RowLevelSecurity::enable('confirmation_calls');

        DB::statement(<<<'SQL'
            create table confirmation_attempts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                run_id uuid references confirmation_runs (id) on delete set null,
                call_id uuid references confirmation_calls (id) on delete set null,
                channel varchar(16) not null check (channel in ('whatsapp', 'call', 'sms')),
                step varchar(16) not null,
                outcome varchar(32),
                message_id uuid,
                cost_micros integer,
                agent_id uuid,
                note varchar(500),
                callback_at timestamptz,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index confirmation_attempts_order_idx on confirmation_attempts (order_id, created_at)');
        DB::statement('create index confirmation_attempts_workspace_idx on confirmation_attempts (workspace_id, created_at)');
        RowLevelSecurity::enable('confirmation_attempts');

        DB::statement(<<<'SQL'
            create table confirmation_upsells (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null unique references orders_orders (id) on delete cascade,
                run_id uuid references confirmation_runs (id) on delete set null,
                status varchar(16) not null check (status in ('offered', 'accepted', 'declined', 'failed')),
                title varchar(60) not null,
                sku varchar(64),
                price integer not null check (price >= 0),
                currency varchar(3) not null,
                store_synced boolean,
                message_id uuid,
                offered_at timestamptz not null,
                decided_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index confirmation_upsells_workspace_idx on confirmation_upsells (workspace_id, offered_at)');
        RowLevelSecurity::enable('confirmation_upsells');
    }

    public function down(): void
    {
        Schema::dropIfExists('confirmation_upsells');
        Schema::dropIfExists('confirmation_attempts');
        Schema::dropIfExists('confirmation_calls');
        DB::statement('drop index if exists confirmation_runs_message_idx');
        DB::statement('drop index if exists confirmation_runs_phone_idx');
        DB::statement('alter table confirmation_runs drop column if exists customer_phone');
        DB::statement('alter table confirmation_settings drop column if exists ladder, drop column if exists risk_actions, drop column if exists deposits,'
            .' drop column if exists checks, drop column if exists upsell, drop column if exists calls');
    }
};
