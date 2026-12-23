<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The command bar (M5) finds an order by its number: an exact match per workspace. A plain b-tree on the column (no
 * expression: under row-level security only leakproof operators reach an index, and `=` on text is one). Built
 * concurrently-safe in size terms: one entry per order. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists orders_orders_number_idx on orders_orders (workspace_id, number)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists orders_orders_number_idx');
    }
};
