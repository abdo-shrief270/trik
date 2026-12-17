<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments, WP20 (#205, #215, #189, #191). New shard tables only, plus nullable columns on payments_deposits (small:
 * links ran only on the fake gateway behind `deposit_links`):
 *  - payments_accounts: the seller's gateway accounts (ADR 0005), credentials and webhook secret encrypted
 *    (EncryptedColumns); payments_account_route() finds an account's workspace from its webhook URL (ids only).
 *  - payments_links: a payment page on the seller's account for an order: the whole amount, a prepaid offer with its
 *    discount, or a deposit; what was paid and refunded.
 *  - payments_events: each gateway event once (idempotency), with what it moved.
 *  - payments_settings: the prepaid offer (discount, when it is offered, how long the link lives).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table payments_accounts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                provider varchar(16) not null,
                label varchar(80),
                credentials text,
                webhook_secret text,
                status varchar(16) not null default 'active' check (status in ('active', 'disconnected')),
                is_default boolean not null default false,
                last_error varchar(255),
                connected_by uuid,
                created_at timestamptz, updated_at timestamptz
            )
            SQL);
        DB::statement("create unique index payments_accounts_provider on payments_accounts (workspace_id, provider) where status = 'active'");
        DB::statement("create unique index payments_accounts_default on payments_accounts (workspace_id) where is_default and status = 'active'");
        RowLevelSecurity::enable('payments_accounts');

        DB::statement(<<<'SQL'
            create table payments_links (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                account_id uuid references payments_accounts (id) on delete set null,
                provider varchar(16) not null,
                purpose varchar(16) not null check (purpose in ('order', 'prepaid', 'deposit')),
                deposit_id uuid, -- the deposit is created with this id right after its link (no FK: the link comes first)
                amount bigint not null check (amount > 0),
                discount bigint not null default 0 check (discount >= 0),
                currency char(3) not null,
                status varchar(16) not null default 'open' check (status in ('open', 'paid', 'failed', 'expired', 'cancelled', 'refunded')),
                token_hash char(64),
                reference varchar(128),
                url text,
                transaction_id varchar(64),
                paid_amount bigint,
                refunded_amount bigint not null default 0,
                expires_at timestamptz not null,
                paid_at timestamptz,
                sent_message_id uuid,
                created_by uuid,
                created_at timestamptz, updated_at timestamptz
            )
            SQL);
        // one open link per order and purpose (a deposit's link follows its deposit)
        DB::statement("create unique index payments_links_open on payments_links (order_id, purpose) where status = 'open'");
        DB::statement('create unique index payments_links_token on payments_links (token_hash) where token_hash is not null');
        DB::statement('create index payments_links_order on payments_links (order_id, created_at desc)');
        DB::statement("create index payments_links_due on payments_links (expires_at) where status = 'open'");
        DB::statement('create index payments_links_list on payments_links (workspace_id, created_at desc, id desc)');
        RowLevelSecurity::enable('payments_links');

        DB::statement(<<<'SQL'
            create table payments_events (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                link_id uuid references payments_links (id) on delete cascade,
                provider varchar(16) not null,
                event_key varchar(160) not null,
                type varchar(16) not null,
                amount bigint,
                currency char(3),
                outcome varchar(32) not null,
                created_at timestamptz
            )
            SQL);
        DB::statement('create unique index payments_events_once on payments_events (workspace_id, provider, event_key)');
        DB::statement('create index payments_events_link on payments_events (link_id, created_at)');
        RowLevelSecurity::enable('payments_events');

        DB::statement(<<<'SQL'
            create table payments_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                prepaid_enabled boolean not null default false,
                prepaid_on_confirm boolean not null default false,
                prepaid_discount_type varchar(8) not null default 'percent' check (prepaid_discount_type in ('percent', 'fixed')),
                prepaid_discount_value integer not null default 0 check (prepaid_discount_value >= 0),
                link_hours smallint not null default 24 check (link_hours between 1 and 168),
                language varchar(2) not null default 'ar' check (language in ('ar', 'en')),
                created_at timestamptz, updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('payments_settings');

        DB::statement('alter table payments_deposits add column account_id uuid');
        DB::statement('alter table payments_deposits add column link_id uuid');

        // an account's webhook arrives before any workspace is known (ADR 0015): one narrow lookup, ids only
        DB::statement(<<<'SQL'
            create or replace function payments_account_route(p_id uuid)
            returns table (workspace_id uuid, account_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select a.workspace_id, a.id from payments_accounts a where a.id = p_id and a.status = 'active' limit 1
            $$
            SQL);
        // Trik's own fake page arrives with the link's token only
        DB::statement(<<<'SQL'
            create or replace function payments_link_route(p_token_hash varchar)
            returns table (workspace_id uuid, link_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select l.workspace_id, l.id from payments_links l where l.token_hash = p_token_hash limit 1
            $$
            SQL);
        DB::statement('revoke all on function payments_account_route(uuid) from public');
        DB::statement('revoke all on function payments_link_route(varchar) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function payments_account_route(uuid) to \"{$role}\"");
            DB::statement("grant execute on function payments_link_route(varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists payments_account_route(uuid)');
        DB::statement('drop function if exists payments_link_route(varchar)');
        DB::statement('alter table payments_deposits drop column if exists account_id');
        DB::statement('alter table payments_deposits drop column if exists link_id');
        Schema::dropIfExists('payments_settings');
        Schema::dropIfExists('payments_events');
        Schema::dropIfExists('payments_links');
        Schema::dropIfExists('payments_accounts');
    }
};
