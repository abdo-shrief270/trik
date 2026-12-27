<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Statements that run for every message: the session prepares each once and PostgreSQL keeps its plan. Planning took twice as
 * long as running for the webhook drain (partitioned tables with row-level security have a lot to plan), and was done anew each time.
 *
 * **What may be kept:** a fixed text, so lists go in as one array or JSON value (`= any(?::uuid[])`, `jsonb_to_recordset(?::jsonb)`), never as
 * `(?, ?, …)`; the columns by name, never `*` (a migration that adds one would break the statement); and one good plan for all values. Leave
 * out what needs its values to be planned well (a list with filters, a search).
 *
 * **One plan for every shop.** PostgreSQL reads the session's workspace while it plans, too, to guess how many rows row-level security leaves. A plan made
 * while an empty shop was active finds "all rows of this workspace" the cheapest way, and is then used for the biggest shop: a receipt took 300 ms instead
 * of 13. So keep one plan for all (select(), affect()) only where no index that starts with the workspace fits the statement half: an insert, a
 * lookup by an id, a partial index of what waits. Where one does, use selectFor() or affectFor(), a plan per workspace, or leave it to be planned each time.
 * `KeptPlansTest` runs the drain in an empty shop, then in a big one, and counts the rows PostgreSQL reads.
 *
 * No range whose ends are bindings beside an index that would fit it (`created_at >= ?`): a kept plan guesses it holds a two-hundredth of the table. With
 * `now() - interval '…'` in the text it knows better.
 * PostgreSQL keeps a plan only when one made for the values at hand doesn't look much cheaper: `select generic_plans, custom_plans from
 * pg_prepared_statements` says what it did.
 *
 * **Tenancy:** the workspace isn't part of a plan. Row-level security reads the session's settings each time it runs, and the statement
 * names `workspace_id = ?` as every other does.
 *
 * It runs on the primary, never on a read replica: these are the drain's, and in its transactions.
 */
final class Kept
{
    /**
     * @param  list<mixed>  $bindings
     * @return list<\stdClass>
     */
    public static function select(string $sql, array $bindings = [], ?Connection $db = null): array
    {
        $db ??= DB::connection();

        /** @var list<\stdClass> */
        return $db instanceof TrikPostgresConnection ? $db->selectKept($sql, $bindings) : $db->select($sql, $bindings, false);
    }

    /**
     * With a plan for each of $for (a workspace): for many executions in few workspaces, as a campaign's receipts. For few in many it is worse than
     * planning each time.
     *
     * @param  list<mixed>  $bindings
     * @return list<\stdClass>
     */
    public static function selectFor(string $for, string $sql, array $bindings = [], ?Connection $db = null): array
    {
        $db ??= DB::connection();

        /** @var list<\stdClass> */
        return $db instanceof TrikPostgresConnection ? $db->selectKept($sql, $bindings, $for) : $db->select($sql, $bindings, false);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return int the rows it changed
     */
    public static function affect(string $sql, array $bindings = [], ?Connection $db = null): int
    {
        $db ??= DB::connection();

        return $db instanceof TrikPostgresConnection ? $db->affectKept($sql, $bindings) : $db->affectingStatement($sql, $bindings);
    }

    /**
     * affect() with a plan for each of $for, as selectFor().
     *
     * @param  list<mixed>  $bindings
     * @return int the rows it changed
     */
    public static function affectFor(string $for, string $sql, array $bindings = [], ?Connection $db = null): int
    {
        $db ??= DB::connection();

        return $db instanceof TrikPostgresConnection ? $db->affectKept($sql, $bindings, $for) : $db->affectingStatement($sql, $bindings);
    }

    /**
     * A PostgreSQL array of these values, as one binding (`?::text[]`, `?::uuid[]`). PostgreSQL has no NUL character: a binding ends at the first
     * one, and the array with it, so they are left out.
     *
     * @param  array<array-key, string|null>  $values
     */
    public static function array(array $values): string
    {
        return '{'.implode(',', array_map(static fn (?string $v): string => $v === null ? 'null' : '"'.addcslashes(str_replace("\0", '', $v), '"\\').'"', $values)).'}';
    }
}
