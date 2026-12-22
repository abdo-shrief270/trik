<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The inbox search by a Messenger, Instagram or website chat person's name or username (review of #592), on a trigram
 * index like the customers' name search (contacts_contacts_name_search_idx): the workspace and the normalised name and
 * username in one text, joined by chr(1) (never typed, stripped from searches, so a match can't span both) (btree_gin,
 * pg_trgm). One index, not one per column: with two (workspace, …) GIN indexes the planner took either one for the
 * workspace alone and filtered every person of the workspace. Before, `like` under row-level security scanned all of the workspace's people (`like` is not
 * leakproof, so no index could take it); the search now goes through channels_search_identities (next migration).
 *
 * Built CONCURRENTLY (the Meta webhook drain writes people), so not in a transaction, in its own migration; an
 * interrupted build leaves an INVALID index, dropped and built again on the next run. The release before never uses
 * it: only writes pay for it meanwhile.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'channels_identities_search_idx' => "channels_identities using gin (workspace_id, trik_search_normalize(coalesce(name, '') || chr(1) || coalesce(username, '')) gin_trgm_ops)",
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement('drop index concurrently if exists '.$name);
            }
            DB::statement("create index concurrently if not exists {$name} on {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('drop index concurrently if exists '.$name);
        }
    }
};
