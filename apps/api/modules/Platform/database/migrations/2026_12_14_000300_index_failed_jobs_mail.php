<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The status page's email signal: queued mail (SendQueuedNotifications) that failed in the last hour. A partial index
 * on just those rows, so the read touches mail failures only, however many other failures the hour holds (security
 * review, PR #500: a flood of other failures used to hide them; matching every payload of a 200,000-failure hour took
 * 13 s, this takes under 1 ms). The predicate must stay exactly `FailedJobs::MAIL_SQL` (StatusTest checks the planner
 * uses it): the payload's text, because a payload holding `\u0000` can't be cast to jsonb.
 *
 * Built concurrently, outside a transaction; an interrupted build leaves an INVALID index, dropped and built again.
 * Runs on every database (trik:migrate): harmless on a shard, where failed_jobs stays empty.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'failed_jobs_mail_failed_at_index';

    private const string MAIL_SQL = <<<'SQL'
        strpos(payload, '"commandName":"Illuminate\\Notifications\\SendQueuedNotifications"') > 0
        SQL;

    public function up(): void
    {
        $invalid = DB::selectOne(
            'select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)',
            ['public.'.self::INDEX],
        );
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::INDEX);
        }
        DB::statement('create index concurrently if not exists '.self::INDEX.' on failed_jobs (failed_at) where '.self::MAIL_SQL);
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::INDEX);
    }
};
