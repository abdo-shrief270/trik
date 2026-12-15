<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WP11 store connectors (#116, #118, #120, #121). Additive only: the previous release keeps working on this schema
 * (new nullable columns with defaults, new tables, a new definer function).
 *
 *  - commerce_stores gains `config` (non-secret platform settings: the WooCommerce address, the spreadsheet and its
 *    columns) and its health (last successful sync, last error as a stable code).
 *  - commerce_products / commerce_customers / commerce_carts: what the stores send besides orders, one row per
 *    (store, external id), versioned by the store's own updated_at like orders (a late delivery never rolls back).
 *  - commerce_api_keys: store API keys (#121), only the SHA-256 is kept; commerce_store_by_api_key() finds the store
 *    from it before any workspace is active (ids only, live keys of active stores only).
 *  - commerce_webhook_endpoints / commerce_webhook_deliveries: signed outbound webhooks and their delivery log.
 *  - commerce_sheet_rows: the orders Trik wrote to a Google Sheet and the status it last wrote (the conflict rule).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table commerce_stores
                add column if not exists config jsonb not null default '{}'::jsonb,
                add column if not exists last_sync_at timestamptz,
                add column if not exists last_error varchar(64),
                add column if not exists last_error_detail text,
                add column if not exists last_error_at timestamptz
            SQL);

        DB::statement(<<<'SQL'
            create table commerce_products (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                external_id varchar(64) not null,
                title varchar(500) not null,
                status varchar(20) not null default 'active',
                sku varchar(100),
                price bigint,
                currency char(3),
                stock integer,
                image_url text,
                url text,
                variants jsonb not null default '[]'::jsonb,
                source_updated_at timestamptz not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (store_id, external_id)
            )
            SQL);
        DB::statement("create index commerce_products_active_idx on commerce_products (workspace_id, title) where status = 'active'");
        RowLevelSecurity::enable('commerce_products');

        DB::statement(<<<'SQL'
            create table commerce_customers (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                external_id varchar(64) not null,
                phone varchar(32),
                name varchar(255),
                email varchar(255),
                orders_count integer,
                total_spent bigint,
                accepts_marketing boolean,
                source_updated_at timestamptz not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (store_id, external_id)
            )
            SQL);
        DB::statement('create index commerce_customers_phone_idx on commerce_customers (workspace_id, phone) where phone is not null');
        RowLevelSecurity::enable('commerce_customers');

        DB::statement(<<<'SQL'
            create table commerce_carts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                external_id varchar(128) not null,
                phone varchar(32),
                name varchar(255),
                email varchar(255),
                currency char(3),
                total bigint,
                items jsonb not null default '[]'::jsonb,
                recovery_url text,
                status varchar(16) not null default 'open',
                completed_at timestamptz,
                source_updated_at timestamptz not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (store_id, external_id)
            )
            SQL);
        DB::statement("create index commerce_carts_open_idx on commerce_carts (workspace_id, source_updated_at) where status = 'open'");
        RowLevelSecurity::enable('commerce_carts');

        DB::statement(<<<'SQL'
            create table commerce_api_keys (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                name varchar(80) not null,
                prefix varchar(24) not null,
                key_hash char(64) not null unique,
                scopes jsonb not null default '[]'::jsonb,
                created_by uuid,
                last_used_at timestamptz,
                expires_at timestamptz,
                revoked_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index commerce_api_keys_store_idx on commerce_api_keys (store_id, created_at)');
        RowLevelSecurity::enable('commerce_api_keys');

        DB::statement(<<<'SQL'
            create table commerce_webhook_endpoints (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                url text not null,
                secret text not null,
                events jsonb not null default '[]'::jsonb,
                active boolean not null default true,
                consecutive_failures integer not null default 0,
                last_delivery_at timestamptz,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index commerce_webhook_endpoints_store_idx on commerce_webhook_endpoints (store_id)');
        RowLevelSecurity::enable('commerce_webhook_endpoints');

        DB::statement(<<<'SQL'
            create table commerce_webhook_deliveries (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                endpoint_id uuid not null references commerce_webhook_endpoints (id) on delete cascade,
                event varchar(40) not null,
                event_id uuid not null,
                payload jsonb not null,
                status varchar(16) not null default 'pending',
                attempts smallint not null default 0,
                next_attempt_at timestamptz,
                response_status smallint,
                response_excerpt varchar(300),
                error varchar(120),
                duration_ms integer,
                delivered_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement("create index commerce_webhook_deliveries_due_idx on commerce_webhook_deliveries (next_attempt_at) where status = 'pending'");
        DB::statement('create index commerce_webhook_deliveries_log_idx on commerce_webhook_deliveries (endpoint_id, id desc)');
        DB::statement('create index commerce_webhook_deliveries_age_idx on commerce_webhook_deliveries (created_at)');
        RowLevelSecurity::enable('commerce_webhook_deliveries');

        DB::statement(<<<'SQL'
            create table commerce_sheet_rows (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                store_id uuid not null references commerce_stores (id) on delete cascade,
                order_id uuid not null,
                order_number varchar(64) not null,
                written_status varchar(32) not null,
                written_at timestamptz not null,
                primary key (store_id, order_id)
            )
            SQL);
        DB::statement('create index commerce_sheet_rows_number_idx on commerce_sheet_rows (store_id, order_number)');
        RowLevelSecurity::enable('commerce_sheet_rows');

        DB::statement(<<<'SQL'
            create or replace function commerce_store_by_api_key(p_hash varchar)
            returns table (workspace_id uuid, store_id uuid, key_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$ select k.workspace_id, k.store_id, k.id from commerce_api_keys k
                  join commerce_stores s on s.id = k.store_id
                  where k.key_hash = p_hash and k.revoked_at is null and (k.expires_at is null or k.expires_at > now())
                    and s.status = 'active' $$
            SQL);
        DB::statement('revoke all on function commerce_store_by_api_key(varchar) from public');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function commerce_store_by_api_key(varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists commerce_store_by_api_key(varchar)');
        foreach (['commerce_sheet_rows', 'commerce_webhook_deliveries', 'commerce_webhook_endpoints', 'commerce_api_keys', 'commerce_carts', 'commerce_customers', 'commerce_products'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('alter table commerce_stores drop column if exists config, drop column if exists last_sync_at, drop column if exists last_error, drop column if exists last_error_detail, drop column if exists last_error_at');
    }
};
