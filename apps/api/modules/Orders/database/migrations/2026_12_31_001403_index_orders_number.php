<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The command bar (M5) finds an order by its number: an exact match per workspace. A plain b-tree on the column (no
 * expression: under row-level security only leakproof operators reach an index, and `=` on text is one).
 *
 * Built CONCURRENTLY (stores and the chat write orders all the time), so not in a transaction, in its own migration;
 * an interrupted build leaves an INVALID index, dropped and built again on the next run. The release before never
 * uses it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'orders_orders_number_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create index concurrently if not exists '.self::NAME.' on orders_orders (workspace_id, number)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
