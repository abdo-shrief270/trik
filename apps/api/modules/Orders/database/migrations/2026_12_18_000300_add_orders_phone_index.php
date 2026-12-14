<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The phone search on the orders list (#91): the start of the customer's stored digits, `like '2010%'`, which only a
 * varchar_pattern_ops index can serve (equality too: the customer history's `customer_phone = ?` uses it as well).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists orders_orders_phone_idx on orders_orders (workspace_id, customer_phone varchar_pattern_ops)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists orders_orders_phone_idx');
    }
};
