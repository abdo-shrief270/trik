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
     * @param  list<mixed>  $bindings
     * @return int the rows it changed
     */
    public static function affect(string $sql, array $bindings = [], ?Connection $db = null): int
    {
        $db ??= DB::connection();

        return $db instanceof TrikPostgresConnection ? $db->affectKept($sql, $bindings) : $db->affectingStatement($sql, $bindings);
    }

    /**
     * A PostgreSQL array of these values, as one binding (`?::text[]`, `?::uuid[]`).
     *
     * @param  array<array-key, string|null>  $values
     */
    public static function array(array $values): string
    {
        return '{'.implode(',', array_map(static fn (?string $v): string => $v === null ? 'null' : '"'.addcslashes($v, '"\\').'"', $values)).'}';
    }
}
