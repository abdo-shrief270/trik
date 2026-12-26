<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What was agreed with the customer, so that the store and the courier ask for the right goods and the right money
 * (#111, #116, #191):
 *  - amount_paid: what the customer has paid so far through Trik (deposits, payment links), and what a prepaid store
 *    order had paid when a person changed its items; the cash to collect is the total less this;
 *  - paid_discount: the discount given for paying online, which the store doesn't know about;
 *  - store_paid: what a prepaid order had paid when its items were changed: a store that only says "paid" means this much;
 *  - items_base: the store's own lines and delivery fee when a person changed the items in Trik, kept until the store
 *    has the change (a store that changed them too is never overwritten);
 *  - items_synced_at: when the store had the changed items (null: not yet).
 * Nullable columns without a default: no rewrite, and v1.12.0 keeps reading and writing orders without them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            alter table orders_orders
                add column if not exists amount_paid bigint,
                add column if not exists paid_discount bigint,
                add column if not exists store_paid bigint,
                add column if not exists items_base jsonb,
                add column if not exists items_synced_at timestamptz
        SQL);
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders drop column if exists items_synced_at, drop column if exists items_base, drop column if exists store_paid, drop column if exists paid_discount, drop column if exists amount_paid');
    }
};
