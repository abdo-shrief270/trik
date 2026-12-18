<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The built-in catalogue (#119), part two, outside a transaction so the previous release keeps reading and writing
 * `commerce_products` (store syncs write it all day): the source check added NOT VALID is validated (a scan under a
 * lock that lets reads and writes through), and the SKU indexes are built CONCURRENTLY. A built-in SKU names one product
 * of the workspace (orders, re-orders and stock checks match items by it). A half-built index from an interrupted run is
 * dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'commerce_products_builtin_sku_idx' => "unique index concurrently if not exists commerce_products_builtin_sku_idx on commerce_products (workspace_id, lower(sku)) where source = 'builtin' and sku is not null and status <> 'deleted'",
        'commerce_products_sku_idx' => "index concurrently if not exists commerce_products_sku_idx on commerce_products (workspace_id, lower(sku)) where sku is not null and status = 'active'",
    ];

    public function up(): void
    {
        DB::statement('alter table commerce_products validate constraint commerce_products_source_check');
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement('drop index concurrently if exists '.$name);
            }
            DB::statement('create '.$definition);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('drop index concurrently if exists '.$name);
        }
    }
};
