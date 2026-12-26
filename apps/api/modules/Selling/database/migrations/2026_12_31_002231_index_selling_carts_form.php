<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One order per order form (#112): two sends of the same form at once end with one order. Built CONCURRENTLY (the release
 * before keeps writing), so not in a transaction; an interrupted build leaves an INVALID index, dropped and built again on
 * the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'selling_carts_form_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create unique index concurrently if not exists '.self::NAME.' on selling_carts (workspace_id, form_id) where form_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
