<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The matching message behind an inbox search result (#548): for the customers of one page of results, each one's
 * newest message whose text matches, so the list can show a snippet. A narrow SECURITY DEFINER function like
 * whatsapp_search_message_phones (row-level security keeps `like` out of the trigram index): it applies the active
 * workspace itself, takes at most 200 phones and returns only their own messages' text. A new function, nothing
 * else changes: the previous release never calls it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function whatsapp_search_message_matches(p_query text, p_since timestamptz, p_phones varchar[])
            returns table (contact_phone varchar, message_id uuid, created_at timestamptz, body_text text)
            language plpgsql stable security definer set search_path = pg_catalog, public
            as $$
            declare
                ws uuid := nullif(current_setting('app.workspace_id', true), '')::uuid;
            begin
                if ws is null or not ws = any(coalesce(string_to_array(nullif(current_setting('app.workspace_ids', true), ''), ',')::uuid[], '{}'::uuid[]))
                   or length(trik_search_normalize(coalesce(p_query, ''))) < 3 or p_since is null or coalesce(cardinality(p_phones), 0) = 0 then
                    return;
                end if;
                return query execute
                    'select distinct on (m.contact_phone) m.contact_phone::varchar, m.id, m.created_at,
                            left(coalesce(case pg_catalog.jsonb_typeof(m.body -> ''text'') when ''string'' then m.body ->> ''text'' end,
                                 m.body #>> ''{text,body}'', m.body #>> ''{interactive,body,text}'', m.body #>> ''{image,caption}'',
                                 m.body #>> ''{video,caption}'', m.body #>> ''{document,caption}'', ''''), 4000)
                     from whatsapp_messages m
                     where m.workspace_id = $1 and m.created_at >= $2 and m.contact_phone = any($4)
                       and whatsapp_message_search_text(m.body) like trik_search_pattern($3)
                     order by m.contact_phone, m.created_at desc, m.id desc'
                    using ws, p_since, p_query, p_phones[1:200];
            end
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        DB::statement('revoke all on function whatsapp_search_message_matches(text, timestamptz, varchar[]) from public');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function whatsapp_search_message_matches(text, timestamptz, varchar[]) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists whatsapp_search_message_matches(text, timestamptz, varchar[])');
    }
};
