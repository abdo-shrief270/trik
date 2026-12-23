<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The orders list's courier and deposit filters and the search by tracking number (W5), each only on the orders that have
 * one: without them, a courier with few orders, a shop with few deposits or a number that matches nothing walks every
 * order of the workspace.
 *
 * Built CONCURRENTLY (the release before keeps writing), so not in a transaction; an interrupted build leaves an INVALID
 * index, dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'orders_orders_courier_idx' => '(workspace_id, courier, placed_at desc, id desc) where courier is not null',
        'orders_orders_deposit_idx' => '(workspace_id, placed_at desc, id desc) where deposit_status is not null',
        'orders_orders_tracking_idx' => '(workspace_id, tracking_number) where tracking_number is not null',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement("drop index concurrently if exists {$name}");
            }
            DB::statement("create index concurrently if not exists {$name} on orders_orders {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
