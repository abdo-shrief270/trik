<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deposits for risky cash-on-delivery orders (#191, #192): asked as a payment link on the seller's own gateway, or as a
 * manual transfer (InstaPay, a wallet) that an agent marks received with a proof image. At most one open deposit per
 * order (partial unique index). The link's token is stored hashed. Trik never holds the money (ADR 0005).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table payments_deposits (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                customer_phone varchar(32) not null,
                amount integer not null check (amount > 0),
                currency varchar(3) not null,
                method varchar(16) not null check (method in ('link', 'manual')),
                status varchar(16) not null check (status in ('requested', 'paid', 'waived', 'expired', 'cancelled')),
                gateway varchar(16),
                reference varchar(128),
                link_token_hash varchar(64) unique,
                link_url text,
                instructions varchar(500),
                language varchar(2) not null default 'ar',
                expires_at timestamptz,
                reminded_at timestamptz,
                paid_at timestamptz,
                received_via varchar(16),
                received_amount integer,
                received_by uuid,
                proof_disk varchar(32),
                proof_path varchar(255),
                proof_mime varchar(64),
                note varchar(500),
                waived_by uuid,
                waive_reason varchar(500),
                requested_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index payments_deposits_open on payments_deposits (order_id) where status = 'requested'");
        DB::statement("create index payments_deposits_due on payments_deposits (expires_at) where status = 'requested'");
        DB::statement('create index payments_deposits_order on payments_deposits (order_id, created_at desc)');
        DB::statement('create index payments_deposits_phone on payments_deposits (workspace_id, customer_phone)');
        RowLevelSecurity::enable('payments_deposits');

        // the fake gateway's page and a gateway's webhook arrive before any workspace is known (ADR 0015): one narrow
        // lookup, by the link's token hash or by the deposit's id (the merchant reference a gateway sends back)
        DB::statement(<<<'SQL'
            create or replace function payments_deposit_route(p_token_hash varchar, p_id uuid)
            returns table (workspace_id uuid, deposit_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select d.workspace_id, d.id from payments_deposits d
                where (p_token_hash is not null and d.link_token_hash = p_token_hash) or (p_id is not null and d.id = p_id)
                limit 1
            $$
            SQL);
        DB::statement('revoke all on function payments_deposit_route(varchar, uuid) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function payments_deposit_route(varchar, uuid) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists payments_deposit_route(varchar, uuid)');
        Schema::dropIfExists('payments_deposits');
    }
};
