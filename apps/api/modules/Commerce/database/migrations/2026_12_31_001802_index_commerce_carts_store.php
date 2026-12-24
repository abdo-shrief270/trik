<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Carts left behind this week" on a store's own page: one store's carts of the last days, open and completed. Built
 * CONCURRENTLY (the release before keeps writing), so not in a transaction; an interrupted build leaves an INVALID index,
 * dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'commerce_carts_store_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create index concurrently if not exists '.self::NAME.' on commerce_carts (store_id, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
