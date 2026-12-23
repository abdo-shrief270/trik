<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The consent summary's latest changes (W33): the newest records of one workspace. Without it the planner walks the whole
 * ledger backwards by id until it has met 20 rows of the workspace, every row for one that has few.
 *
 * Built CONCURRENTLY (the inbox and imports write consent), so not in a transaction, in its own migration; an
 * interrupted build leaves an INVALID index, dropped and built again on the next run. The release before never needs it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'contacts_consents_recent_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create index concurrently if not exists '.self::NAME.' on contacts_consents (workspace_id, id desc)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
