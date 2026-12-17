<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Orders by branch (#291): the board's branch filter, the funnel by branch and the foreign key's `on delete set null`.
 * Partial (routed orders only), built concurrently so the release before keeps writing orders. A half-built index from
 * an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.orders_orders_branch_idx']);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists orders_orders_branch_idx');
        }
        DB::statement('create index concurrently if not exists orders_orders_branch_idx on orders_orders (branch_id, placed_at) where branch_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists orders_orders_branch_idx');
    }
};
