<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When a person sold the order knowing that its stock is short (new stock is on its way): the customer's yes confirms it
 * (#199). A nullable column without a default: no rewrite, and v1.12.0 keeps working without it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table orders_orders add column if not exists stock_accepted_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders drop column if exists stock_accepted_at');
    }
};
