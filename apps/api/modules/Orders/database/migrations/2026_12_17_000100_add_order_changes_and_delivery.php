<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order operations in chat (#111, #112, #113):
 *  - orders_orders: the conversation an order was created from (#112), when a person last changed its items (#111: the
 *    store's later updates keep them, as they keep a fixed address), and the courier's delivery status (#113: picked
 *    up … delivered, returned). Nullable columns without a default: adding them rewrites nothing.
 *  - orders_change_requests: what a customer asked to change over WhatsApp, until a person approves or rejects it.
 *    One open request per order (partial unique index); `collecting` waits for the customer's words.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table orders_orders
                add column if not exists conversation_id uuid,
                add column if not exists items_edited_at timestamptz,
                add column if not exists delivery_status varchar(24),
                add column if not exists delivery_status_at timestamptz
            SQL);

        DB::statement(<<<'SQL'
            create table orders_change_requests (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                kind varchar(16) not null check (kind in ('items', 'address', 'other')),
                status varchar(16) not null check (status in ('collecting', 'pending', 'approved', 'rejected', 'cancelled')),
                source varchar(16) not null check (source in ('customer', 'agent')),
                contact_phone varchar(32) not null,
                customer_text text,
                proposed jsonb,
                applied jsonb,
                run_id uuid,
                number_id uuid,
                last_inbound_message_id uuid,
                decided_by uuid,
                decided_at timestamptz,
                reason text,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index orders_change_requests_open on orders_change_requests (order_id) where status in ('collecting', 'pending')");
        DB::statement("create index orders_change_requests_phone on orders_change_requests (workspace_id, contact_phone) where status = 'collecting'");
        DB::statement('create index orders_change_requests_order on orders_change_requests (order_id, created_at desc)');
        RowLevelSecurity::enable('orders_change_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('orders_change_requests');
        DB::statement('alter table orders_orders drop column if exists delivery_status_at, drop column if exists delivery_status, drop column if exists items_edited_at, drop column if exists conversation_id');
    }
};
