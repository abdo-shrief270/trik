<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The built-in catalogue (#119) for sellers without an online store, next to the products the stores sync:
 *  - commerce_products gains `source` (store | builtin), a description, a weight (the shipping calculator, #122) and an
 *    image from the Media library. A built-in product has no store (store_id null) and its external id is its own id;
 *    store products keep their (store, external id) key and their versioning.
 *  - commerce_collections and commerce_collection_products: named, ordered groups of products (built-in or synced) to
 *    send as a list (#213).
 * Additive and safe while the previous release serves: the old code always writes a store_id and never reads the new
 * columns (they all have defaults or are nullable).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table commerce_products
                add column if not exists source varchar(10) not null default 'store',
                add column if not exists description text,
                add column if not exists weight_grams integer,
                add column if not exists media_id uuid references media_files (id) on delete set null,
                add column if not exists created_by uuid
            SQL);
        DB::statement('alter table commerce_products alter column store_id drop not null');
        // a store product always has its store, a built-in one never; NOT VALID first so the check takes no long lock
        DB::statement(<<<'SQL'
            do $$ begin
                if not exists (select 1 from pg_constraint where conname = 'commerce_products_source_check') then
                    alter table commerce_products add constraint commerce_products_source_check
                        check ((source = 'store' and store_id is not null) or (source = 'builtin' and store_id is null)) not valid;
                end if;
            end $$
            SQL);
        DB::statement('alter table commerce_products validate constraint commerce_products_source_check');
        DB::statement("do \$\$ begin if not exists (select 1 from pg_constraint where conname = 'commerce_products_weight_check') then alter table commerce_products add constraint commerce_products_weight_check check (weight_grams is null or weight_grams between 0 and 1000000) not valid; end if; end \$\$");
        // a built-in SKU names one product of the workspace (orders, re-orders and stock checks match items by it)
        DB::statement("create unique index if not exists commerce_products_builtin_sku_idx on commerce_products (workspace_id, lower(sku)) where source = 'builtin' and sku is not null and status <> 'deleted'");
        DB::statement("create index if not exists commerce_products_sku_idx on commerce_products (workspace_id, lower(sku)) where sku is not null and status = 'active'");

        DB::statement(<<<'SQL'
            create table if not exists commerce_collections (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(60) not null,
                description varchar(500),
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create unique index if not exists commerce_collections_name_idx on commerce_collections (workspace_id, lower(name))');
        RowLevelSecurity::enable('commerce_collections');

        DB::statement(<<<'SQL'
            create table if not exists commerce_collection_products (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                collection_id uuid not null references commerce_collections (id) on delete cascade,
                product_id uuid not null references commerce_products (id) on delete cascade,
                position smallint not null,
                primary key (collection_id, product_id)
            )
            SQL);
        DB::statement('create index if not exists commerce_collection_products_product_idx on commerce_collection_products (product_id)');
        RowLevelSecurity::enable('commerce_collection_products');
    }

    public function down(): void
    {
        DB::statement('drop table if exists commerce_collection_products');
        DB::statement('drop table if exists commerce_collections');
        DB::statement("delete from commerce_products where source = 'builtin'");
        DB::statement('drop index if exists commerce_products_builtin_sku_idx');
        DB::statement('drop index if exists commerce_products_sku_idx');
        DB::statement('alter table commerce_products drop constraint if exists commerce_products_source_check');
        DB::statement('alter table commerce_products drop constraint if exists commerce_products_weight_check');
        DB::statement('alter table commerce_products alter column store_id set not null');
        DB::statement('alter table commerce_products drop column if exists source, drop column if exists description, drop column if exists weight_grams, drop column if exists media_id, drop column if exists created_by');
    }
};
