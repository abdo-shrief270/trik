<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Database;

use App\Support\Sharding\Catalog;
use Modules\Platform\Application\TableStats;
use stdClass;

/**
 * Rows from pg_class, scaled to the table's current size the way the planner does: reltuples / relpages (rows per
 * page at the last analyse) × the pages it has now. reltuples is -1 (and relpages 0) until the first vacuum or
 * analyse: the estimate is unknown then.
 */
final class PostgresTableStats implements TableStats
{
    public function size(string $table): array
    {
        $row = Catalog::selectOne(<<<'SQL'
            select c.reltuples::float8 as reltuples, c.relpages::int8 as relpages,
                   pg_relation_size(c.oid) as heap_bytes, pg_total_relation_size(c.oid) as total_bytes,
                   current_setting('block_size')::int8 as block_size
            from pg_class c where c.oid = to_regclass(?)
            SQL, ['public.'.$table]);
        if (! $row instanceof stdClass) {
            return ['rows' => null, 'bytes' => 0];
        }
        $tuples = (float) $row->reltuples;
        $pages = (int) $row->relpages;
        $rows = $tuples >= 0 && $pages > 0
            ? (int) round($tuples / $pages * ((int) $row->heap_bytes / max(1, (int) $row->block_size)))
            : null;

        return ['rows' => $rows, 'bytes' => (int) $row->total_bytes];
    }
}
