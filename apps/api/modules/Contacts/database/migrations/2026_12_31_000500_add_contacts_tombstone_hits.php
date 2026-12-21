<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The tombstone lookup of a contact insert (#588 follow-up). ContactDirectory::resolve() inserts the contacts and looks
 * up the erased customers' "do not message" tombstones in one statement, so the webhook drain's statement count stays
 * the same. A plain `select` there reads the statement's snapshot, taken before the insert: when an erasure holds the
 * contact's row (locked, deleted, tombstone written) the insert waits for it, then creates the contact again once the
 * erasure commits, and the lookup, still on the old snapshot, misses the tombstone the erasure just wrote.
 *
 * This function is VOLATILE (plpgsql takes a fresh snapshot for its query) and is called with an argument computed
 * from the insert's rows, so it runs after the insert has finished waiting and sees what the erasure committed.
 * SECURITY INVOKER: row-level security applies as for any read of the table (the active workspace). The hashes are
 * compared as `bpchar[]` (the column is char(64)): as `text` the primary key can't be used and every contact insert of
 * the webhook drain would read all of the workspace's tombstones.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function contacts_tombstone_hits(p_hashes text[], p_after bigint)
            returns setof text
            language plpgsql volatile set search_path = pg_catalog, public
            as $$
            begin
                -- p_after: the number of rows the caller's insert wrote; passing it makes the insert finish first
                return query select t.phone_hash::text from contacts_optout_tombstones t
                    where t.workspace_id = nullif(current_setting('app.workspace_id', true), '')::uuid
                      and t.phone_hash = any(coalesce(p_hashes, '{}'::text[])::bpchar[]);
            end
            $$
            SQL);
        DB::statement('revoke all on function contacts_tombstone_hits(text[], bigint) from public');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function contacts_tombstone_hits(text[], bigint) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists contacts_tombstone_hits(text[], bigint)');
    }
};
