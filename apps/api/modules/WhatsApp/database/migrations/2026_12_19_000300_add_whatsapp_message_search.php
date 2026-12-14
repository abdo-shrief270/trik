<?php

declare(strict_types=1);

use App\Support\Database\MonthlyPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Message text search for the inbox (#69): the words of a message (a customer's text or caption, the business's text,
 * buttons body or caption), normalised (trik_search_normalize), in a GIN trigram index with the workspace (btree_gin),
 * on every monthly partition. Row-level security keeps `like` out of index conditions (it isn't leakproof), so the
 * search runs in a narrow SECURITY DEFINER function that applies the active workspace itself and returns customers'
 * phone numbers only, newest conversation first. Searches cover a bounded time span, so partitions are pruned.
 *
 * The index is built without blocking the webhook path: a plain `create index` on the partitioned table would hold a
 * SHARE lock on every partition (no inserts, no status updates) for the whole build (~60 µs a row: about a minute per
 * million messages). So: the parent's index on ONLY the table (empty and invalid), each partition's built CONCURRENTLY
 * and attached; the parent's turns valid with the last one, and partitions created later get it automatically. Not in
 * a transaction (concurrent builds can't run in one); an interrupted build leaves an INVALID index, dropped and built
 * again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'whatsapp_messages_search_idx';

    private const string COLUMNS = 'using gin (workspace_id, whatsapp_message_search_text(body) gin_trgm_ops)';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function whatsapp_message_search_text(p jsonb) returns text
            language sql immutable strict parallel safe
            as $$
                select public.trik_search_normalize(coalesce(
                    case pg_catalog.jsonb_typeof(p -> 'text') when 'string' then p ->> 'text' end,
                    p #>> '{text,body}',
                    p #>> '{interactive,body,text}',
                    p #>> '{image,caption}',
                    p #>> '{video,caption}',
                    p #>> '{document,caption}',
                    ''
                ))
            $$
            SQL);
        DB::statement('create index if not exists '.self::INDEX.' on only whatsapp_messages '.self::COLUMNS);
        foreach (MonthlyPartitions::partitions('whatsapp_messages') as $partition) {
            $this->indexPartition($partition);
        }
        DB::statement(<<<'SQL'
            create or replace function whatsapp_search_message_phones(p_query text, p_since timestamptz, p_limit integer)
            returns setof varchar
            language plpgsql stable security definer set search_path = pg_catalog, public
            as $$
            declare
                ws uuid := nullif(current_setting('app.workspace_id', true), '')::uuid;
            begin
                if ws is null or not ws = any(coalesce(string_to_array(nullif(current_setting('app.workspace_ids', true), ''), ',')::uuid[], '{}'::uuid[]))
                   or length(trik_search_normalize(coalesce(p_query, ''))) < 3 or p_since is null then
                    return;
                end if;
                return query execute
                    'select m.contact_phone from whatsapp_messages m
                     where m.workspace_id = $1 and m.created_at >= $2 and whatsapp_message_search_text(m.body) like trik_search_pattern($3)
                     group by m.contact_phone order by max(m.created_at) desc limit $4'
                    using ws, p_since, p_query, least(greatest(coalesce(p_limit, 1), 1), 200);
            end
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        DB::statement('revoke all on function whatsapp_search_message_phones(text, timestamptz, integer) from public');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function whatsapp_search_message_phones(text, timestamptz, integer) to \"{$role}\"");
        }
    }

    private function indexPartition(string $partition): void
    {
        if (preg_match('/^whatsapp_messages_[a-z0-9_]+$/', $partition) !== 1) {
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
        $index = substr($partition, 0, 63 - strlen('_search_idx')).'_search_idx';
        $state = DB::selectOne(
            'select not i.indisvalid as invalid, exists (select 1 from pg_inherits h where h.inhrelid = i.indexrelid) as attached
             from pg_index i where i.indexrelid = to_regclass(?)',
            ['public.'.$index],
        );
        if ($state !== null && (bool) $state->invalid) {
            DB::statement("drop index concurrently if exists \"{$index}\"");
            $state = null;
        }
        if ($state === null) {
            DB::statement("create index concurrently if not exists \"{$index}\" on \"{$partition}\" ".self::COLUMNS);
        }
        if ($state === null || ! (bool) $state->attached) {
            DB::statement('alter index '.self::INDEX." attach partition \"{$index}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists whatsapp_search_message_phones(text, timestamptz, integer)');
        DB::statement('drop index if exists whatsapp_messages_search_idx');
        DB::statement('drop function if exists whatsapp_message_search_text(jsonb)');
    }
};
