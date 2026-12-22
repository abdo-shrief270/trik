<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * channels_search_identities(query, limit): the people of the active workspace whose normalised name or username
 * contains the text, newest message first, ids only (review of #592). A narrow SECURITY DEFINER function, the same rules
 * as contacts_search_names: it applies the workspace itself, from the settings the policies read (the active workspace,
 * which must also be readable), so the trigram index of the previous migration can take the search (the same
 * expression: name and username joined by chr(1), which is stripped from the query); search_path
 * pinned; nothing without a workspace or for fewer than 2 characters; at most 200.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function channels_search_identities(p_query text, p_limit integer)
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
                    'select i.id from channels_identities i where i.workspace_id = $1'
                    ' and trik_search_normalize(coalesce(i.name, '''') || chr(1) || coalesce(i.username, '''')) like trik_search_pattern($2)'
                    ' order by i.last_inbound_at desc nulls last, i.id desc limit $3'
                    using ws, replace(p_query, chr(1), ''), least(greatest(coalesce(p_limit, 1), 1), 200);
            end
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        DB::statement('revoke all on function channels_search_identities(text, integer) from public');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function channels_search_identities(text, integer) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists channels_search_identities(text, integer)');
    }
};
