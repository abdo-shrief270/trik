<?php

declare(strict_types=1);

use App\Support\Database\MonthlyPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The deliveries of a number still to be applied, in order (ProcessWebhookEvents takes them number by number). Partial:
 * only what waits, so it stays small. Built concurrently on each partition and attached, so the intake is never
 * blocked; safe to run again after an interruption.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string TABLE = 'whatsapp_webhook_events';

    private const string INDEX = 'whatsapp_webhook_events_ordered_idx';

    private const string COLUMNS = '(number_id, created_at, id) where processed_at is null and not only_statuses';

    public function up(): void
    {
        DB::statement("set lock_timeout = '5s'");
        try {
            DB::statement('create index if not exists '.self::INDEX.' on only '.self::TABLE.' '.self::COLUMNS);
            foreach (MonthlyPartitions::partitions(self::TABLE) as $partition) {
                $this->indexPartition($partition);
            }
        } finally {
            DB::statement('reset lock_timeout');
        }
    }

    private function indexPartition(string $partition): void
    {
        if (preg_match('/^whatsapp_webhook_events_[a-z0-9_]+$/', $partition) !== 1) {
            throw new InvalidArgumentException("Unexpected partition name: {$partition}");
        }
        $done = DB::selectOne(
            'select 1 as one from pg_inherits h join pg_index i on i.indexrelid = h.inhrelid
             where h.inhparent = to_regclass(?) and i.indrelid = to_regclass(?) and i.indisvalid',
            ['public.'.self::INDEX, 'public.'.$partition],
        );
        if ($done !== null) {
            return; // built and attached already (a partition created after the parent's index)
        }
        $index = $partition.'_ordered_idx';
        $state = DB::selectOne('select i.indisvalid as valid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$index]);
        // a concurrent build waits for every transaction open in the database, and nobody waits for it: a report that runs for
        // a minute must not fail the deploy
        DB::statement("set lock_timeout = '5min'");
        if ($state !== null && ! (bool) $state->valid) {
            DB::statement("drop index concurrently if exists \"{$index}\""); // left by an interrupted build
            $state = null;
        }
        if ($state === null) {
            DB::statement("create index concurrently if not exists \"{$index}\" on \"{$partition}\" ".self::COLUMNS);
        }
        DB::statement("set lock_timeout = '5s'");
        DB::statement('alter index '.self::INDEX." attach partition \"{$index}\"");
    }

    public function down(): void
    {
        DB::statement('drop index if exists '.self::INDEX);
    }
};
