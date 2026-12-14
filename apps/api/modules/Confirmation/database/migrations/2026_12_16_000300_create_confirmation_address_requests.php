<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Address capture in chat (#108): asking a customer for their address over WhatsApp, and reading their reply.
 *  - confirmation_address_requests: one open request per order at most (partial unique index); the customer's
 *    replies so far, the confidence of the last one, when a person takes over (expires_at, the minute tick).
 *  - confirmation_settings: address_capture (ask instead of escalating when Confirm meets a bad address; off by
 *    default since 2026-12-14, before any release shipped it on: see turn_address_capture_off_by_default) and the
 *    template to ask with outside the 24-hour window.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table confirmation_address_requests (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                run_id uuid references confirmation_runs (id) on delete set null,
                contact_phone varchar(32) not null,
                number_id uuid references whatsapp_numbers (id) on delete set null,
                status varchar(16) not null check (status in ('awaiting', 'completed', 'escalated', 'cancelled')),
                trigger varchar(16) not null check (trigger in ('confirmation', 'agent')),
                channel varchar(16) not null check (channel in ('session', 'template')),
                asked varchar(16) not null default 'address',
                replies smallint not null default 0,
                text text,
                location jsonb,
                confidence smallint,
                outcome varchar(32),
                requested_by uuid,
                last_message_id uuid,
                last_inbound_message_id uuid,
                expires_at timestamptz,
                resolved_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index confirmation_address_requests_open on confirmation_address_requests (order_id) where status = 'awaiting'");
        DB::statement("create index confirmation_address_requests_phone on confirmation_address_requests (workspace_id, contact_phone) where status = 'awaiting'");
        DB::statement("create index confirmation_address_requests_due on confirmation_address_requests (expires_at) where status = 'awaiting'");
        DB::statement('create index confirmation_address_requests_order on confirmation_address_requests (order_id, created_at desc)');
        RowLevelSecurity::enable('confirmation_address_requests');

        DB::statement('alter table confirmation_settings add column if not exists address_capture boolean not null default false, add column if not exists address_template_name varchar(512)');
    }

    public function down(): void
    {
        DB::statement('alter table confirmation_settings drop column if exists address_template_name, drop column if exists address_capture');
        Schema::dropIfExists('confirmation_address_requests');
    }
};
