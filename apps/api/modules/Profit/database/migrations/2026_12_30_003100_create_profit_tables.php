<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * True profit and ad spend (#220–#224). All on the workspace's shard, under row-level security. Money is integer minor
 * units; every amount in profit_orders and profit_daily is in the workspace's currency.
 *
 *  - profit_settings: the seller's cost assumptions (shipping when the courier's fee is unknown, the return leg of a
 *    refused order, the cash-collection fee, the payment fee of prepaid orders).
 *  - profit_product_costs: a cost per SKU with the day it takes effect. An order is costed with the row in effect on the
 *    day it was placed (as-of lookup), so a new cost never rewrites the margin of past orders.
 *  - profit_fx_rates: the seller's stored exchange rates (1 unit of `currency` = rate_micros / 1e6 units of the
 *    workspace's currency), with the day they take effect. Ad spend and costs in another currency use them.
 *  - profit_ad_accounts: connected ad accounts (Meta, TikTok, Google, Snapchat); tokens encrypted with APP_KEY.
 *  - profit_ad_spend: daily spend per campaign / ad set / ad, from an account's API or a CSV. Re-imports replace.
 *  - profit_orders: each order's computed profit and its parts (one row per order), recomputed per day.
 *  - profit_daily: the rollup per day and dimension (all, product, campaign, courier, governorate, source, agent), each
 *    day rebuilt from profit_orders when one of its orders, costs or spend changes.
 * Additive only: the previous release never reads these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table profit_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                shipping_cost bigint check (shipping_cost between 0 and 100000000),
                return_cost bigint check (return_cost between 0 and 100000000),
                cod_fee_bps integer check (cod_fee_bps between 0 and 10000),
                cod_fee_fixed bigint check (cod_fee_fixed between 0 and 100000000),
                payment_fee_bps integer check (payment_fee_bps between 0 and 10000),
                include_message_costs boolean not null default true,
                updated_by uuid,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('profit_settings');

        DB::statement(<<<'SQL'
            create table profit_product_costs (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                sku varchar(100) not null,
                cost bigint not null check (cost between 0 and 10000000000),
                currency char(3) not null,
                effective_from date not null,
                note varchar(200),
                source varchar(8) not null default 'manual' check (source in ('manual', 'csv')),
                created_by uuid,
                created_at timestamptz not null default now(),
                unique (workspace_id, sku, effective_from)
            )
            SQL);
        DB::statement('create index profit_product_costs_list_idx on profit_product_costs (workspace_id, id desc)');
        RowLevelSecurity::enable('profit_product_costs');

        DB::statement(<<<'SQL'
            create table profit_fx_rates (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                currency char(3) not null,
                effective_from date not null,
                rate_micros bigint not null check (rate_micros between 1 and 1000000000000000),
                created_by uuid,
                created_at timestamptz not null default now(),
                primary key (workspace_id, currency, effective_from)
            )
            SQL);
        RowLevelSecurity::enable('profit_fx_rates');

        DB::statement(<<<'SQL'
            create table profit_ad_accounts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                platform varchar(12) not null check (platform in ('meta', 'tiktok', 'google', 'snapchat')),
                external_id varchar(64) not null,
                name varchar(120) not null,
                currency char(3) not null,
                access_token text,
                refresh_token text,
                token_expires_at timestamptz,
                status varchar(12) not null default 'active' check (status in ('active', 'error')),
                last_synced_at timestamptz,
                last_error varchar(64),
                last_error_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                unique (workspace_id, platform, external_id)
            )
            SQL);
        RowLevelSecurity::enable('profit_ad_accounts');

        DB::statement(<<<'SQL'
            create table profit_ad_spend (
                id uuid not null,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                platform varchar(12) not null check (platform in ('meta', 'tiktok', 'google', 'snapchat', 'other')),
                day date not null,
                campaign_id varchar(100) not null default '',
                adset_id varchar(100) not null default '',
                ad_id varchar(100) not null default '',
                account_id uuid references profit_ad_accounts (id) on delete set null,
                campaign_name varchar(255),
                adset_name varchar(255),
                ad_name varchar(255),
                currency char(3) not null,
                spend bigint not null check (spend between 0 and 100000000000),
                spend_converted bigint check (spend_converted >= 0),
                impressions bigint not null default 0 check (impressions >= 0),
                clicks bigint not null default 0 check (clicks >= 0),
                source varchar(4) not null check (source in ('api', 'csv')),
                updated_at timestamptz not null default now(),
                primary key (workspace_id, platform, day, campaign_id, adset_id, ad_id)
            )
            SQL);
        DB::statement('create unique index profit_ad_spend_id_idx on profit_ad_spend (id)');
        DB::statement('create index profit_ad_spend_day_idx on profit_ad_spend (workspace_id, day desc, id desc)');
        DB::statement("create index profit_ad_spend_ad_idx on profit_ad_spend (workspace_id, ad_id, day) where ad_id <> ''");
        RowLevelSecurity::enable('profit_ad_spend');

        DB::statement(<<<'SQL'
            create table profit_orders (
                order_id uuid primary key references orders_orders (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                day date not null,
                status varchar(20) not null,
                outcome varchar(10) not null check (outcome in ('open', 'delivered', 'refused', 'cancelled')),
                currency char(3) not null,
                revenue bigint not null default 0,
                product_cost bigint not null default 0,
                shipping_cost bigint not null default 0,
                return_cost bigint not null default 0,
                cod_fee bigint not null default 0,
                payment_fee bigint not null default 0,
                message_cost bigint not null default 0,
                ad_cost bigint not null default 0,
                profit bigint not null default 0,
                missing jsonb not null default '[]',
                attribution varchar(140),
                computed_at timestamptz not null
            )
            SQL);
        DB::statement('create index profit_orders_day_idx on profit_orders (workspace_id, day)');
        RowLevelSecurity::enable('profit_orders');

        DB::statement(<<<'SQL'
            create table profit_daily (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                day date not null,
                dimension varchar(12) not null check (dimension in ('all', 'product', 'campaign', 'courier', 'governorate', 'source', 'agent')),
                key varchar(140) not null,
                label varchar(255),
                orders integer not null default 0,
                delivered integer not null default 0,
                refused integer not null default 0,
                cancelled integer not null default 0,
                open integer not null default 0,
                estimated integer not null default 0,
                units integer not null default 0,
                revenue bigint not null default 0,
                product_cost bigint not null default 0,
                shipping_cost bigint not null default 0,
                return_cost bigint not null default 0,
                cod_fee bigint not null default 0,
                payment_fee bigint not null default 0,
                message_cost bigint not null default 0,
                ad_cost bigint not null default 0,
                unallocated_cost bigint not null default 0,
                profit bigint not null default 0,
                refreshed_at timestamptz not null,
                primary key (workspace_id, dimension, day, key)
            )
            SQL);
        RowLevelSecurity::enable('profit_daily');
    }

    public function down(): void
    {
        foreach (['profit_daily', 'profit_orders', 'profit_ad_spend', 'profit_ad_accounts', 'profit_fx_rates', 'profit_product_costs', 'profit_settings'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
