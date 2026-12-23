<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * How many comments a post has, and how many are open (W16): shown on every comment, so without it each page of the
 * queue reads every comment the workspace ever got.
 *
 * Built CONCURRENTLY (the release before keeps writing), so not in a transaction; an interrupted build leaves an INVALID
 * index, dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'channels_comments_post_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::INDEX]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::INDEX);
        }
        DB::statement('create index concurrently if not exists '.self::INDEX.' on channels_comments (account_id, post_id, status) where post_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::INDEX);
    }
};
