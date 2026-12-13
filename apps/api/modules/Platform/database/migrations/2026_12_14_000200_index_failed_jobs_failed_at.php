<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Time-bounded reads of failed_jobs (the failed-jobs watch, HQ health, the status page, the daily prune) use
 * `failed_at` ranges; the framework's index leads with connection and queue. Built concurrently, so a large table
 * (4.8 M rows once) keeps taking failures while it builds; `include (queue)` answers the per-queue counts from the
 * index alone. A concurrent build that was interrupted leaves an INVALID index behind: it is dropped and built again.
 *
 * Not in a transaction (create index concurrently can't run in one). Runs on every database (trik:migrate):
 * harmless on a shard, where failed_jobs stays empty.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'failed_jobs_failed_at_index';

    public function up(): void
    {
        $invalid = DB::selectOne(
            'select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)',
            ['public.'.self::INDEX],
        );
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::INDEX);
        }
        DB::statement('create index concurrently if not exists '.self::INDEX.' on failed_jobs (failed_at) include (queue)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::INDEX);
    }
};
