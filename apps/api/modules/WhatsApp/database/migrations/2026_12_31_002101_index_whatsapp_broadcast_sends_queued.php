<?php

declare(strict_types=1);

use App\Support\Database\MonthlyPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A broadcast's queued sends, oldest first: every claim reads the first few hundred instead of sorting all that wait (a
 * campaign of a million took half a second per batch). Built on each partition concurrently, outside a transaction,
 * while the release before keeps writing, then attached to the parent (new partitions get it from there). An index left
 * half-built by an interrupted run is dropped and built again. No `if not exists` on the builds: when the connection is lost
 * in the middle of one, Laravel sends the statement once more, and it would take the half-built index for a finished one.
 *
 * Making the parent's index and attaching a partition's need a lock that stops writes for a moment. Behind a long
 * transaction (a big campaign being queued) they give up after 5 seconds instead of holding every other writer up: run
 * the migration again. The builds themselves stop nobody and wait as long as they need.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'whatsapp_broadcast_sends_waiting_idx';

    private const string ON = '(broadcast_id, id) where status = \'queued\'';

    public function up(): void
    {
        $this->briefly('create index if not exists '.self::INDEX.' on only whatsapp_broadcast_sends '.self::ON);

        foreach (MonthlyPartitions::partitions('whatsapp_broadcast_sends') as $partition) {
            $attached = DB::selectOne('select 1 as ok from pg_inherits h join pg_index i on i.indexrelid = h.inhrelid where h.inhparent = to_regclass(?) and i.indrelid = to_regclass(?) and i.indisvalid', ['public.'.self::INDEX, 'public.'.$partition]);
            if ($attached !== null) {
                continue;
            }
            $name = $partition.'_waiting_idx';
            $index = DB::selectOne('select i.indisvalid as valid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($index !== null && ! (bool) $index->valid) {
                DB::statement("drop index concurrently if exists \"{$name}\"");
                $index = null;
            }
            if ($index === null) {
                DB::statement("create index concurrently \"{$name}\" on \"{$partition}\" ".self::ON);
            }
            $this->briefly('alter index '.self::INDEX." attach partition \"{$name}\"");
        }
    }

    private function briefly(string $sql): void
    {
        DB::statement("set lock_timeout = '5s'");
        try {
            DB::statement($sql);
        } finally {
            DB::statement('reset lock_timeout');
        }
    }

    public function down(): void
    {
        DB::statement('drop index if exists '.self::INDEX);
    }
};
