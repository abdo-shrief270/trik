<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The inbox search by a Messenger, Instagram or website chat person's name or username (review of #592), on trigram
 * indexes like the customers' name search (contacts_contacts_name_search_idx): the workspace and the normalised text
 * (btree_gin, pg_trgm). Before, `like` under row-level security scanned all of the workspace's people (`like` is not
 * leakproof, so no index could take it); the search now goes through channels_search_identities (next migration).
 *
 * Built CONCURRENTLY (the Meta webhook drain writes people), so not in a transaction, in its own migration; an
 * interrupted build leaves an INVALID index, dropped and built again on the next run. The release before never uses
 * them: only writes pay for them meanwhile.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'channels_identities_name_search_idx' => 'channels_identities using gin (workspace_id, trik_search_normalize(name) gin_trgm_ops)',
        'channels_identities_username_search_idx' => 'channels_identities using gin (workspace_id, trik_search_normalize(username) gin_trgm_ops)',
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
