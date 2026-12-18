<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Couriers, WP20 (#202, #195, #196, #203, #204, #197). New shard tables only, plus nullable columns on
 * couriers_shipments (small: no real courier has booked in production yet) and couriers_settings:
 *  - couriers_accounts: the seller's courier accounts, credentials and webhook secret encrypted (EncryptedColumns);
 *    couriers_account_route() finds an account's workspace from its webhook URL (ids only).
 *  - couriers_shipments gains the account, the kind (`delivery`, or `return` for a return pickup), the place (for the
 *    scorecard), attempts, delivery and settlement facts, the label and the polling clock. One delivery per order now
 *    (a partial unique index) so a return pickup can sit next to it.
 *  - couriers_handoffs: a bulk handoff and each order's result.
 *  - couriers_settlements: imported settlement reports (COD collected, fees, settlement date).
 *  - couriers_rescues: the message after a failed attempt and what the customer chose.
 *  - couriers_suggestions: the suggested courier per order and the seller's decision (overrides logged).
 *  - couriers_returns: return and exchange requests, their photos, pickup and refund or exchange.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table couriers_accounts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                provider varchar(32) not null,
                label varchar(80) not null,
                credentials text,
                webhook_secret text,
                status varchar(16) not null default 'active' check (status in ('active', 'disconnected')),
                is_default boolean not null default false,
                last_error varchar(255),
                connected_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index couriers_accounts_provider on couriers_accounts (workspace_id, provider) where status = 'active'");
        DB::statement("create unique index couriers_accounts_default on couriers_accounts (workspace_id) where is_default and status = 'active'");
        RowLevelSecurity::enable('couriers_accounts');

        DB::statement('alter table couriers_shipments add column account_id uuid references couriers_accounts (id) on delete set null');
        DB::statement("alter table couriers_shipments add column kind varchar(16) not null default 'delivery' check (kind in ('delivery', 'return'))");
        DB::statement('alter table couriers_shipments add column governorate varchar(8)');
        DB::statement('alter table couriers_shipments add column area varchar(120)');
        DB::statement('alter table couriers_shipments add column cod_amount bigint');
        DB::statement('alter table couriers_shipments add column attempts smallint not null default 0');
        DB::statement('alter table couriers_shipments add column delivered_at timestamptz');
        DB::statement('alter table couriers_shipments add column returned_at timestamptz');
        DB::statement('alter table couriers_shipments add column waybill varchar(64)');
        DB::statement('alter table couriers_shipments add column label_path varchar(255)');
        DB::statement('alter table couriers_shipments add column cod_collected bigint');
        DB::statement('alter table couriers_shipments add column fees bigint');
        DB::statement('alter table couriers_shipments add column settled_at date');
        DB::statement('alter table couriers_shipments add column settlement_id uuid');
        DB::statement('alter table couriers_shipments add column last_event_at timestamptz');
        DB::statement('alter table couriers_shipments add column next_poll_at timestamptz');
        DB::statement('drop index if exists couriers_shipments_order');
        DB::statement("create unique index couriers_shipments_order on couriers_shipments (order_id) where kind = 'delivery'");
        DB::statement('create index couriers_shipments_return_order on couriers_shipments (order_id) where kind = \'return\'');
        DB::statement('create index couriers_shipments_scorecard on couriers_shipments (workspace_id, created_at)');
        // the polling fallback: shipments still on their way, by when they are next due
        DB::statement("create index couriers_shipments_poll on couriers_shipments (next_poll_at) where next_poll_at is not null and status is distinct from 'delivered' and status is distinct from 'returned'");

        DB::statement(<<<'SQL'
            alter table couriers_settings
                add column rescue_enabled boolean not null default false,
                add column rescue_template_name varchar(512),
                add column rescue_days smallint not null default 3 check (rescue_days between 1 and 3)
            SQL);

        DB::statement(<<<'SQL'
            create table couriers_handoffs (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid references couriers_accounts (id) on delete set null,
                status varchar(16) not null default 'running' check (status in ('running', 'done')),
                total integer not null,
                booked integer not null default 0,
                failed integer not null default 0,
                results jsonb not null default '{}',
                requested_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                finished_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('couriers_handoffs');

        DB::statement(<<<'SQL'
            create table couriers_settlements (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid references couriers_accounts (id) on delete set null,
                provider varchar(32) not null,
                reference varchar(128) not null,
                source varchar(8) not null check (source in ('api', 'csv')),
                settled_on date,
                lines integer not null default 0,
                matched integer not null default 0,
                cod_collected bigint not null default 0,
                fees bigint not null default 0,
                currency varchar(3) not null,
                unmatched jsonb not null default '[]',
                imported_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_settlements_once on couriers_settlements (workspace_id, provider, reference)');
        DB::statement('create index couriers_settlements_list on couriers_settlements (workspace_id, created_at desc, id desc)');
        RowLevelSecurity::enable('couriers_settlements');

        DB::statement(<<<'SQL'
            create table couriers_rescues (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                shipment_id uuid not null references couriers_shipments (id) on delete cascade,
                attempt smallint not null,
                status varchar(20) not null check (status in ('scheduled', 'sent', 'skipped', 'awaiting_address', 'rescheduled', 'address_updated', 'needs_agent', 'expired', 'closed')),
                customer_phone varchar(32) not null,
                reason varchar(64),
                channel varchar(16) check (channel in ('session', 'template')),
                number_id uuid,
                message_id uuid,
                due_at timestamptz,
                expires_at timestamptz,
                answer varchar(16) check (answer in ('date', 'address')),
                chosen_date date,
                address_text varchar(1000),
                courier_result varchar(64),
                answered_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_rescues_once on couriers_rescues (shipment_id, attempt)');
        DB::statement('create index couriers_rescues_order on couriers_rescues (order_id, created_at desc)');
        DB::statement("create index couriers_rescues_due on couriers_rescues (due_at) where status = 'scheduled'");
        DB::statement("create index couriers_rescues_expiry on couriers_rescues (expires_at) where status in ('sent', 'awaiting_address')");
        DB::statement("create index couriers_rescues_awaiting on couriers_rescues (workspace_id, customer_phone) where status = 'awaiting_address'");
        RowLevelSecurity::enable('couriers_rescues');

        DB::statement(<<<'SQL'
            create table couriers_suggestions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                suggested_account_id uuid references couriers_accounts (id) on delete set null,
                suggested_provider varchar(32),
                basis varchar(16) not null check (basis in ('area', 'governorate', 'overall', 'default', 'none')),
                candidates jsonb not null default '[]',
                chosen_account_id uuid references couriers_accounts (id) on delete set null,
                chosen_provider varchar(32),
                overridden boolean,
                override_reason varchar(255),
                decided_by uuid,
                decided_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_suggestions_order on couriers_suggestions (order_id)');
        DB::statement('create index couriers_suggestions_overrides on couriers_suggestions (workspace_id, decided_at desc) where overridden');
        RowLevelSecurity::enable('couriers_suggestions');

        DB::statement(<<<'SQL'
            create table couriers_returns (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                contact_id uuid,
                kind varchar(16) not null check (kind in ('return', 'exchange')),
                status varchar(16) not null check (status in ('requested', 'approved', 'rejected', 'pickup_booked', 'picked_up', 'received', 'refunded', 'exchanged', 'closed', 'cancelled')),
                reason_code varchar(24) not null check (reason_code in ('damaged', 'wrong_item', 'not_as_described', 'size', 'changed_mind', 'late', 'other')),
                reason varchar(1000),
                items jsonb not null default '[]',
                photos jsonb not null default '[]',
                pickup_shipment_id uuid references couriers_shipments (id) on delete set null,
                refund_amount bigint check (refund_amount >= 0),
                refund_method varchar(16) check (refund_method in ('cash', 'wallet', 'bank', 'gateway', 'store_credit')),
                refund_reference varchar(128),
                exchange_order_id uuid references orders_orders (id) on delete set null,
                decision_note varchar(500),
                requested_by uuid,
                decided_by uuid,
                decided_at timestamptz,
                received_at timestamptz,
                resolved_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index couriers_returns_open on couriers_returns (order_id) where status not in ('rejected', 'refunded', 'exchanged', 'closed', 'cancelled')");
        DB::statement('create index couriers_returns_list on couriers_returns (workspace_id, status, created_at desc, id desc)');
        DB::statement('create index couriers_returns_order on couriers_returns (order_id, created_at desc)');
        RowLevelSecurity::enable('couriers_returns');

        // a courier account's webhook (`/webhooks/couriers/{provider}/{account}`) arrives before any workspace is known
        DB::statement(<<<'SQL'
            create or replace function couriers_account_route(p_account uuid)
            returns table (workspace_id uuid, account_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$ select a.workspace_id, a.id from couriers_accounts a where a.id = p_account and a.status = 'active' $$
            SQL);
        DB::statement('revoke all on function couriers_account_route(uuid) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function couriers_account_route(uuid) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists couriers_account_route(uuid)');
        Schema::dropIfExists('couriers_returns');
        Schema::dropIfExists('couriers_suggestions');
        Schema::dropIfExists('couriers_rescues');
        Schema::dropIfExists('couriers_settlements');
        Schema::dropIfExists('couriers_handoffs');
        DB::statement('alter table couriers_settings drop column if exists rescue_enabled, drop column if exists rescue_template_name, drop column if exists rescue_days');
        DB::statement('drop index if exists couriers_shipments_order');
        DB::statement('drop index if exists couriers_shipments_return_order');
        DB::statement('drop index if exists couriers_shipments_scorecard');
        DB::statement('drop index if exists couriers_shipments_poll');
        foreach (['account_id', 'kind', 'governorate', 'area', 'cod_amount', 'attempts', 'delivered_at', 'returned_at', 'waybill', 'label_path',
            'cod_collected', 'fees', 'settled_at', 'settlement_id', 'last_event_at', 'next_poll_at'] as $column) {
            DB::statement("alter table couriers_shipments drop column if exists {$column}");
        }
        DB::statement('create unique index if not exists couriers_shipments_order on couriers_shipments (order_id)');
        Schema::dropIfExists('couriers_accounts');
    }
};
