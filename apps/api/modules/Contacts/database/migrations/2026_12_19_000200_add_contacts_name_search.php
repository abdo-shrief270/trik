<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Name search for the inbox (#69). Under row-level security only leakproof operators reach an index, and `like` (the
 * trigram operator) isn't one: the search goes through a narrow SECURITY DEFINER function that applies the workspace
 * itself, from the same settings the policies read (the active workspace, which must also be readable), and returns
 * contact ids only. The GIN index holds the workspace and the normalised name (btree_gin).
 *
 * Built CONCURRENTLY (the webhook path upserts contacts), so not in a transaction; an interrupted build leaves an
 * INVALID index, dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'contacts_contacts_name_search_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::INDEX]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::INDEX);
        }
        DB::statement('create index concurrently if not exists '.self::INDEX.' on contacts_contacts using gin (workspace_id, trik_search_normalize(name) gin_trgm_ops)');
        DB::statement(<<<'SQL'
            create or replace function contacts_search_names(p_query text, p_limit integer)
            returns setof uuid
            language plpgsql stable security definer set search_path = pg_catalog, public
            as $$
            declare
                ws uuid := nullif(current_setting('app.workspace_id', true), '')::uuid;
            begin
                if ws is null or not ws = any(coalesce(string_to_array(nullif(current_setting('app.workspace_ids', true), ''), ',')::uuid[], '{}'::uuid[]))
                   or length(trik_search_normalize(coalesce(p_query, ''))) < 2 then
                    return;
                end if;
                -- dynamic, so each search is planned with its own pattern
                return query execute
                    'select c.id from contacts_contacts c where c.workspace_id = $1 and trik_search_normalize(c.name) like trik_search_pattern($2) order by c.created_at desc limit $3'
                    using ws, p_query, least(greatest(coalesce(p_limit, 1), 1), 200);
            end
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        DB::statement('revoke all on function contacts_search_names(text, integer) from public');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function contacts_search_names(text, integer) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists contacts_search_names(text, integer)');
        DB::statement('drop index concurrently if exists '.self::INDEX);
    }
};
