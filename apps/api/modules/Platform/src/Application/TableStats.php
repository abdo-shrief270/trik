<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

/**
 * A catalog table's size without counting it: Postgres' own statistics (never `count(*)`, which reads every row of a
 * table that can hold millions). Bound to Infrastructure\Database\PostgresTableStats; tests fake it.
 */
interface TableStats
{
    /**
     * @param  string  $table  a table in the public schema
     * @return array{rows: int|null, bytes: int} rows: an estimate, null until the table has been analysed; bytes: its
     *                                           total size on disk (with indexes and TOAST), 0 when it doesn't exist
     */
    public function size(string $table): array;
}
