<?php

declare(strict_types=1);

use App\Support\Database\MonthlyPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A broadcast's queued sends, oldest first: every claim reads the first few hundred instead of sorting all that wait (a
 * campaign of a million took half a second per batch). Built on each partition concurrently, outside a transaction,
 * while the release before keeps writing, then attached to the parent (new partitions get it from there). An index left
 * half-built by an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'whatsapp_broadcast_sends_waiting_idx';

    private const string ON = '(broadcast_id, id) where status = \'queued\'';

    public function up(): void
    {
        DB::statement('create index if not exists '.self::INDEX.' on only whatsapp_broadcast_sends '.self::ON);

        foreach (MonthlyPartitions::partitions('whatsapp_broadcast_sends') as $partition) {
            $attached = DB::selectOne('select 1 as ok from pg_inherits h join pg_index i on i.indexrelid = h.inhrelid where h.inhparent = to_regclass(?) and i.indrelid = to_regclass(?)', ['public.'.self::INDEX, 'public.'.$partition]);
            if ($attached !== null) {
                continue;
            }
            $name = $partition.'_waiting_idx';
            $invalid = DB::selectOne('select 1 as ok from pg_index i where i.indexrelid = to_regclass(?) and not i.indisvalid', ['public.'.$name]);
            if ($invalid !== null) {
                DB::statement("drop index concurrently if exists \"{$name}\"");
            }
            DB::statement("create index concurrently if not exists \"{$name}\" on \"{$partition}\" ".self::ON);
            DB::statement('alter index '.self::INDEX." attach partition \"{$name}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop index if exists '.self::INDEX);
    }
};
