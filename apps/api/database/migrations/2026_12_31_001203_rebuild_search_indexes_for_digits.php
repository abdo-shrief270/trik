<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds the trigram indexes built on trik_search_normalize after 2026_12_31_001202 changed it (Arabic-Indic digits
 * kept): the message search (whatsapp_messages_search_idx, one index per monthly partition), the contact name search
 * (contacts_contacts_name_search_idx) and the Instagram/Messenger people search (channels_identities_search_idx). Their
 * entries still hold the old values, so a search for "٠١٢" would miss old rows. An index that doesn't exist on a
 * database is skipped.
 *
 * REINDEX CONCURRENTLY, one index at a time, outside a transaction: reads and writes (the webhook path, status updates)
 * go on during each build; only a short SHARE UPDATE EXCLUSIVE wait at its start and end, capped by lock_timeout (behind
 * a long transaction the migration fails instead of queueing writers: run it again). An interrupted REINDEX leaves an
 * invalid `…_ccnew` copy (stopped before the swap) or `…_ccold` one (after it): both are dropped first on the next run. Safe to run again (each index is just rebuilt); safe while
 * the previous release serves.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var list<string> */
    private const array INDEXES = ['whatsapp_messages_search_idx', 'contacts_contacts_name_search_idx', 'channels_identities_search_idx'];

    public function up(): void
    {
        DB::statement("set lock_timeout = '10s'");
        try {
            foreach (self::INDEXES as $index) {
                foreach ($this->leaves($index) as $leaf) {
                    $this->dropLeftovers($leaf);
                    DB::statement('reindex index concurrently '.self::quote($leaf));
                }
            }
        } finally {
            DB::statement('reset lock_timeout');
        }
    }

    public function down(): void
    {
        // nothing to undo: the indexes stay valid for the function in place
    }

    /**
     * The index itself, or for a partitioned index each partition's index (REINDEX CONCURRENTLY works on those).
     *
     * @return list<string>
     */
    private function leaves(string $index): array
    {
        $rows = DB::select(<<<'SQL'
            select c.relname as name from pg_class c
             where c.oid in (
                 select i.inhrelid from pg_inherits i where i.inhparent = to_regclass(?)
                 union all
                 select to_regclass(?) where exists (select 1 from pg_class p where p.oid = to_regclass(?) and p.relkind = 'i')
             )
             order by c.relname
            SQL, ['public.'.$index, 'public.'.$index, 'public.'.$index]);

        return array_values(array_map('strval', array_column($rows, 'name')));
    }

    /** Invalid copies a previous, interrupted REINDEX CONCURRENTLY left (`<index>_ccnew`, `_ccold`, `_ccnew1`…; names are [a-z0-9_]). */
    private function dropLeftovers(string $leaf): void
    {
        $rows = DB::select(<<<'SQL'
            select c.relname as name from pg_class c join pg_index i on i.indexrelid = c.oid
             where not i.indisvalid and c.relnamespace = 'public'::regnamespace
               and c.relname ~ ?
            SQL, ['^'.substr($leaf, 0, 50).'.*_cc(new|old)[0-9]*$']);
        foreach (array_column($rows, 'name') as $name) {
            DB::statement('drop index concurrently if exists '.self::quote((string) $name));
        }
    }

    private static function quote(string $name): string
    {
        if (preg_match('/^[a-z0-9_]{1,63}$/', $name) !== 1) {
            throw new InvalidArgumentException("Unexpected index name: {$name}");
        }

        return '"'.$name.'"';
    }
};
