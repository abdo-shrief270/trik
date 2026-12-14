<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Couriers (#113, #114; the courier connectors themselves are #202):
 *  - couriers_settings: which delivery updates go to customers (out for delivery and delivered by default), the
 *    template for each outside the 24-hour window, and the review request after delivery (off by default).
 *  - couriers_shipments: a shipment booked with a courier for an order; (provider, tracking number) is how a courier's
 *    webhook finds it, through couriers_shipment_by_tracking() before any workspace is active (ids only).
 *  - couriers_shipment_events: the courier's tracking events, once each (provider event id).
 *  - couriers_order_messages: what was sent to the customer about the delivery, once per (order, kind): a delivery
 *    status, or `review` (scheduled for `due_at`, then its answer).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table couriers_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                updates jsonb not null default '{"out_for_delivery": true, "delivered": true}',
                templates jsonb not null default '{}',
                language varchar(16) not null default 'ar',
                number_id uuid references whatsapp_numbers (id) on delete set null,
                review_enabled boolean not null default false,
                review_delay_hours smallint not null default 24 check (review_delay_hours between 1 and 168),
                review_template_name varchar(512),
                review_link varchar(500),
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('couriers_settings');

        DB::statement(<<<'SQL'
            create table couriers_shipments (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                provider varchar(32) not null,
                tracking_number varchar(64) not null,
                tracking_url varchar(500),
                status varchar(24),
                status_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_shipments_tracking on couriers_shipments (provider, tracking_number)');
        DB::statement('create unique index couriers_shipments_order on couriers_shipments (order_id)');
        RowLevelSecurity::enable('couriers_shipments');

        DB::statement(<<<'SQL'
            create table couriers_shipment_events (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                shipment_id uuid not null references couriers_shipments (id) on delete cascade,
                provider_event_id varchar(128) not null,
                status varchar(24),
                raw_status varchar(64) not null,
                occurred_at timestamptz not null,
                created_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_shipment_events_once on couriers_shipment_events (shipment_id, provider_event_id)');
        RowLevelSecurity::enable('couriers_shipment_events');

        DB::statement(<<<'SQL'
            create table couriers_order_messages (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                kind varchar(24) not null check (kind in ('picked_up', 'in_transit', 'out_for_delivery', 'failed_attempt', 'delivered', 'returned', 'review')),
                status varchar(16) not null check (status in ('scheduled', 'sent', 'skipped', 'failed', 'answered')),
                channel varchar(16) check (channel in ('session', 'template')),
                number_id uuid,
                message_id uuid,
                due_at timestamptz,
                reason varchar(64),
                rating varchar(8) check (rating in ('good', 'okay', 'bad')),
                answered_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index couriers_order_messages_once on couriers_order_messages (order_id, kind)');
        DB::statement("create index couriers_order_messages_due on couriers_order_messages (due_at) where status = 'scheduled'");
        RowLevelSecurity::enable('couriers_order_messages');

        DB::statement(<<<'SQL'
            create or replace function couriers_shipment_by_tracking(p_provider varchar, p_tracking varchar)
            returns table (workspace_id uuid, shipment_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$ select s.workspace_id, s.id from couriers_shipments s where s.provider = p_provider and s.tracking_number = p_tracking $$
            SQL);
        DB::statement('revoke all on function couriers_shipment_by_tracking(varchar, varchar) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function couriers_shipment_by_tracking(varchar, varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists couriers_shipment_by_tracking(varchar, varchar)');
        Schema::dropIfExists('couriers_order_messages');
        Schema::dropIfExists('couriers_shipment_events');
        Schema::dropIfExists('couriers_shipments');
        Schema::dropIfExists('couriers_settings');
    }
};
