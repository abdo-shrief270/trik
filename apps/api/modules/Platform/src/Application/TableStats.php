<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

/**
 * A catalog table's size without counting it: Postgres' own statistics (never an unbounded `count(*)`, which reads every
 * row of a table that can hold millions). Bound to Infrastructure\Database\PostgresTableStats; tests fake it.
 */
interface TableStats
{
    /**
     * @param  string  $table  a table in the public schema
     * @param  int  $countUpTo  when the statistics are unknown (never analysed, or truncated since), the rows are counted,
     *                          reading at most this many: pass the line that matters (an alert's), since the answer
     *                          can't go past it
     * @return array{rows: int, bytes: int} rows: an estimate (or the bounded count), 0 when the table is empty or doesn't
     *                                      exist; bytes: its total size on disk (with indexes and TOAST), 0 when it
     *                                      doesn't exist
     */
    public function size(string $table, int $countUpTo): array;
}
