<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Support\Realtime\Live;
use Closure;
use Generator;
use Illuminate\Database\PostgresConnection;
use PDO;

/**
 * The app's PostgreSQL connection, ready for read replicas (ADR 0015).
 *
 * With `read` hosts configured, Laravel sends plain selects to a replica and everything else to the primary
 * (transactions and `lockForUpdate` included). Replicas are synchronous with `remote_apply`, so a replica never
 * misses a committed write. This class adds what Laravel doesn't know:
 *
 *  1. **A select that writes or locks goes to the primary**: `insert … returning` run through select(), `for update`,
 *     advisory locks, sequences. On a replica they would fail (read-only), or lock the wrong server.
 *  2. **The read connection announces itself when it opens** (ReadConnectionEstablished), so the tenant settings that
 *     row-level security reads are applied to it too. Laravel only announces the connection as a whole.
 *  3. **Every write says which tables it changed** (Live::wrote()), so the open screens that show them read again,
 *     whichever page, job or webhook it came from.
 */
class TrikPostgresConnection extends PostgresConnection
{
    /** SQL that must run on the primary even when it is sent through select(). */
    private const string WRITES = '/^\s*(?:with\b.*\b(?:insert|update|delete|merge)\b|insert\b|update\b|delete\b|merge\b|call\b)'
        .'|\bfor\s+(?:no\s+key\s+)?(?:update|share)\b|\bfor\s+key\s+share\b|pg_(?:try_)?advisory|\bnextval\s*\(|\bsetval\s*\(/is';

    private const string WRITTEN = '(?:insert\s+into|update|delete\s+from|merge\s+into)\s+(?:only\s+)?"?([a-z_][a-z0-9_]*)';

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
        $writes = self::writes((string) $query);
        $rows = parent::select($query, $bindings, $useReadPdo && ! $writes, $fetchUsing);
        if ($writes && $rows !== []) {
            Live::wrote(self::written((string) $query));
        }

        return $rows;
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     * @return bool
     */
    public function statement($query, $bindings = [])
    {
        $done = parent::statement($query, $bindings);
        Live::wrote(self::written((string) $query));

        return $done;
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     * @return int
     */
    public function affectingStatement($query, $bindings = [])
    {
        $rows = parent::affectingStatement($query, $bindings);
        if ($rows > 0) {
            Live::wrote(self::written((string) $query));
        }

        return $rows;
    }

    /**
     * The tables this SQL writes to. The statement's own name is at its start (an insert can be megabytes long: only that is
     * read); one that begins with `with` is read through. One that names a table it hardly ever changes says itself what it tells, right after
     * that word: `with /* live: table, table *\/ …` (none: nothing), and calls Live::wrote() when it did.
     *
     * @return list<string>
     */
    public static function written(string $query): array
    {
        if (preg_match('/^\s*(?:'.self::WRITTEN.')/i', $query, $m) === 1) {
            return [strtolower($m[1])];
        }
        if (preg_match('~^\s*with\s*/\*\s*live:([a-z0-9_, ]*)\*/~', $query, $m) === 1) {
            return array_values(array_filter(array_map(trim(...), explode(',', $m[1])), fn (string $table): bool => $table !== ''));
        }
        if (preg_match('/^\s*with\b/i', $query) !== 1 || preg_match_all('/\b(?:'.self::WRITTEN.')/i', $query, $m) < 1) {
            return [];
        }

        return array_values(array_unique(array_map(strtolower(...), $m[1])));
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
