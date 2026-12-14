<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Database;

use App\Support\Sharding\Catalog;
use InvalidArgumentException;
use Modules\Platform\Application\TableStats;
use stdClass;

/**
 * Rows from pg_class, scaled to the table's current size the way the planner does: reltuples / relpages (rows per
 * page at the last analyse) × the pages it has now.
 *
 * The statistics are unknown until the first vacuum or analyse, and again after a TRUNCATE (reltuples -1, relpages 0),
 * until autoanalyze runs (after about 50 new rows, which can take days once the cause is fixed). Then the answer is
 * measured instead: an empty heap is 0 rows; otherwise a count that stops at `$countUpTo` rows, so it reads at most
 * that many whatever the table holds. Never "unknown": an alert must be able to close after the table is cleared.
 */
final class PostgresTableStats implements TableStats
{
    public function size(string $table, int $countUpTo): array
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('A table name in the public schema.');
        }
        $row = Catalog::selectOne(<<<'SQL'
            select c.reltuples::float8 as reltuples, c.relpages::int8 as relpages,
                   pg_relation_size(c.oid) as heap_bytes, pg_total_relation_size(c.oid) as total_bytes,
                   current_setting('block_size')::int8 as block_size
            from pg_class c where c.oid = to_regclass(?)
            SQL, ['public.'.$table]);
        if (! $row instanceof stdClass) {
            return ['rows' => 0, 'bytes' => 0];
        }
        $tuples = (float) $row->reltuples;
        $pages = (int) $row->relpages;
        $heap = (int) $row->heap_bytes;
        $bytes = (int) $row->total_bytes;

        if ($heap === 0) {
            return ['rows' => 0, 'bytes' => $bytes]; // nothing on disk: empty, whatever the statistics say
        }
        if ($tuples >= 0 && $pages > 0) {
            return ['rows' => (int) round($tuples / $pages * ($heap / max(1, (int) $row->block_size))), 'bytes' => $bytes];
        }

        $cap = max(1, $countUpTo);
        /** @var stdClass $counted */
        $counted = Catalog::selectOne('select count(*) as n from (select 1 from public.'.$table.' limit ?) r', [$cap]);

        return ['rows' => (int) $counted->n, 'bytes' => $bytes];
    }
}
