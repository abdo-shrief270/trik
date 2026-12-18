<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Selling in chat (WP23): everything on the workspace's shard, under row-level security.
 *  - selling_settings          one row per workspace: receipts, the back-in-stock template, the default parcel weight
 *  - selling_shipping_rates    the seller's delivery fees by governorate and district, by weight (#122)
 *  - selling_discounts         coupons and automatic discounts with limits and dates (#216)
 *  - selling_discount_redemptions  one row per order that used a discount (the limits count them)
 *  - selling_carts             the in-chat cart of a conversation (#214): at most one open cart per conversation
 *  - selling_stock_alerts      back-in-stock requests with the customer's consent (#199)
 * Money in minor units (piastres). New tables only: nothing the previous release reads changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists selling_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                receipts_enabled boolean not null default true,
                language varchar(2) not null default 'ar' check (language in ('ar', 'en')),
                default_weight_grams integer not null default 500 check (default_weight_grams between 0 and 1000000),
                back_in_stock_template varchar(512),
                back_in_stock_template_language varchar(15),
                stock_alert_days smallint not null default 30 check (stock_alert_days between 1 and 90),
                checkout_links_enabled boolean not null default true,
                updated_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        RowLevelSecurity::enable('selling_settings');

        DB::statement(<<<'SQL'
            create table if not exists selling_shipping_rates (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                governorate varchar(8),
                district varchar(32),
                name varchar(60),
                base_fee bigint not null check (base_fee between 0 and 100000000),
                included_grams integer not null default 0 check (included_grams between 0 and 1000000),
                per_kg_fee bigint not null default 0 check (per_kg_fee between 0 and 100000000),
                free_over bigint check (free_over is null or free_over between 0 and 100000000),
                min_days smallint not null default 1 check (min_days between 0 and 60),
                max_days smallint not null default 3 check (max_days between 0 and 60 and max_days >= min_days),
                active boolean not null default true,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (district is null or governorate is not null)
            )
            SQL);
        // one rate per place: everywhere (no governorate), a governorate, or a district of it
        DB::statement("create unique index if not exists selling_shipping_rates_place_idx on selling_shipping_rates (workspace_id, coalesce(governorate, ''), coalesce(district, ''))");
        RowLevelSecurity::enable('selling_shipping_rates');

        DB::statement(<<<'SQL'
            create table if not exists selling_discounts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                code varchar(40),
                name varchar(80) not null,
                kind varchar(16) not null check (kind in ('percent', 'fixed', 'free_shipping')),
                value bigint not null default 0 check (value >= 0 and value <= 100000000),
                max_discount bigint check (max_discount is null or max_discount > 0),
                min_subtotal bigint not null default 0 check (min_subtotal >= 0),
                usage_limit integer check (usage_limit is null or usage_limit > 0),
                per_customer_limit integer check (per_customer_limit is null or per_customer_limit > 0),
                used_count integer not null default 0 check (used_count >= 0),
                starts_at timestamptz,
                ends_at timestamptz,
                active boolean not null default true,
                archived_at timestamptz,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (kind <> 'percent' or (value between 1 and 100)),
                check (ends_at is null or starts_at is null or ends_at > starts_at),
                check (usage_limit is null or used_count <= usage_limit)
            )
            SQL);
        DB::statement('create unique index if not exists selling_discounts_code_idx on selling_discounts (workspace_id, upper(code)) where code is not null and archived_at is null');
        DB::statement('create index if not exists selling_discounts_auto_idx on selling_discounts (workspace_id) where code is null and active and archived_at is null');
        RowLevelSecurity::enable('selling_discounts');

        DB::statement(<<<'SQL'
            create table if not exists selling_discount_redemptions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                discount_id uuid not null references selling_discounts (id) on delete cascade,
                order_id uuid not null references orders_orders (id) on delete cascade,
                contact_id uuid references contacts_contacts (id) on delete set null,
                amount bigint not null check (amount >= 0),
                created_at timestamptz not null default now(),
                unique (discount_id, order_id)
            )
            SQL);
        DB::statement('create index if not exists selling_discount_redemptions_contact_idx on selling_discount_redemptions (discount_id, contact_id)');
        DB::statement('create index if not exists selling_discount_redemptions_order_idx on selling_discount_redemptions (order_id)');
        RowLevelSecurity::enable('selling_discount_redemptions');

        DB::statement(<<<'SQL'
            create table if not exists selling_carts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                status varchar(16) not null default 'open' check (status in ('open', 'checked_out', 'abandoned')),
                origin varchar(16) not null default 'agent' check (origin in ('agent', 'customer', 'reorder')),
                items jsonb not null default '[]'::jsonb,
                discount_code varchar(40),
                address jsonb,
                payment_method varchar(10) not null default 'cod' check (payment_method in ('cod', 'prepaid')),
                note varchar(2000),
                reorder_of uuid references orders_orders (id) on delete set null,
                order_id uuid references orders_orders (id) on delete set null,
                stock_taken boolean not null default false,
                stock_returned_at timestamptz,
                checked_out_at timestamptz,
                checked_out_by uuid,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement("create unique index if not exists selling_carts_open_idx on selling_carts (conversation_id) where status = 'open'");
        DB::statement('create index if not exists selling_carts_order_idx on selling_carts (order_id) where order_id is not null');
        DB::statement('create index if not exists selling_carts_contact_idx on selling_carts (contact_id, updated_at desc)');
        RowLevelSecurity::enable('selling_carts');

        DB::statement(<<<'SQL'
            create table if not exists selling_stock_alerts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                product_id uuid not null references commerce_products (id) on delete cascade,
                variant_id varchar(64),
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                status varchar(16) not null default 'waiting' check (status in ('waiting', 'notified', 'cancelled', 'expired')),
                consent_source varchar(16) not null check (consent_source in ('customer_tap', 'agent')),
                consented_at timestamptz not null,
                recorded_by uuid,
                expires_at timestamptz not null,
                notified_at timestamptz,
                message_id uuid,
                outcome varchar(32),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement("create unique index if not exists selling_stock_alerts_waiting_idx on selling_stock_alerts (product_id, coalesce(variant_id, ''), contact_id) where status = 'waiting'");
        DB::statement("create index if not exists selling_stock_alerts_due_idx on selling_stock_alerts (product_id) where status = 'waiting'");
        DB::statement('create index if not exists selling_stock_alerts_contact_idx on selling_stock_alerts (contact_id)');
        DB::statement('create index if not exists selling_stock_alerts_list_idx on selling_stock_alerts (workspace_id, created_at desc, id desc)');
        RowLevelSecurity::enable('selling_stock_alerts');
    }

    public function down(): void
    {
        foreach (['selling_stock_alerts', 'selling_carts', 'selling_discount_redemptions', 'selling_discounts', 'selling_shipping_rates', 'selling_settings'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
