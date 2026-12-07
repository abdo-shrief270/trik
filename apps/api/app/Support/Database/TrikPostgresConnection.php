<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Generator;
use Illuminate\Database\PostgresConnection;
use PDO;

/**
 * The app's PostgreSQL connection, ready for read replicas (ADR 0015).
 *
 * With `read` hosts configured, Laravel sends plain selects to a replica and everything else to the primary
 * (transactions and `lockForUpdate` included). Replicas are synchronous with `remote_apply`, so a replica never
 * misses a committed write. This class adds the two things Laravel doesn't know:
 *
 *  1. **A select that writes or locks goes to the primary**: `insert … returning` run through select(), `for update`,
 *     advisory locks, sequences. On a replica they would fail (read-only), or lock the wrong server.
 *  2. **The read connection announces itself when it opens** (ReadConnectionEstablished), so the tenant settings that
 *     row-level security reads are applied to it too. Laravel only announces the connection as a whole.
 */
class TrikPostgresConnection extends PostgresConnection
{
    /** SQL that must run on the primary even when it is sent through select(). */
    private const string WRITES = '/^\s*(?:with\b.*\b(?:insert|update|delete|merge)\b|insert\b|update\b|delete\b|merge\b|call\b)'
        .'|\bfor\s+(?:no\s+key\s+)?(?:update|share)\b|\bfor\s+key\s+share\b|pg_(?:try_)?advisory|\bnextval\s*\(|\bsetval\s*\(/is';

    public static function writes(string $query): bool
    {
        return preg_match(self::WRITES, $query) === 1;
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     * @param  bool  $useReadPdo
     * @param  array<int, mixed>  $fetchUsing
     * @return array<int, mixed>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return parent::select($query, $bindings, $useReadPdo && ! self::writes((string) $query), $fetchUsing);
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     * @param  bool  $useReadPdo
     * @param  array<int, mixed>  $fetchUsing
     * @return array<int, mixed>
     */
    public function selectResultSets($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return parent::selectResultSets($query, $bindings, $useReadPdo && ! self::writes((string) $query), $fetchUsing);
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     * @param  bool  $useReadPdo
     * @param  array<int, mixed>  $fetchUsing
     * @return Generator<int, mixed>
     */
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return parent::cursor($query, $bindings, $useReadPdo && ! self::writes((string) $query), $fetchUsing);
    }

    /** True when reads go to their own connection (a replica), not the primary's. */
    public function hasReadReplica(): bool
    {
        $read = $this->getRawReadPdo();

        return $read !== null && $read !== $this->getRawPdo();
    }

    public function getReadPdo()
    {
        $pending = $this->readPdo instanceof Closure;
        $pdo = parent::getReadPdo();

        if ($pending && $this->readPdo instanceof PDO && $pdo === $this->readPdo) {
            $this->event(new ReadConnectionEstablished($this, $pdo));
        }

        return $pdo;
    }
}
