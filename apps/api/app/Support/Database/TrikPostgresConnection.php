<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Support\Realtime\Live;
use Closure;
use Generator;
use Illuminate\Database\PostgresConnection;
use PDO;
use Pdo\Pgsql;
use PDOException;
use PDOStatement;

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
 *
 * And two that save PostgreSQL work: statements that run again and again keep their plan (Kept), and the session is told its
 * workspace only when that changed (holds(), for TenantContext).
 */
class TrikPostgresConnection extends PostgresConnection
{
    /** SQL that must run on the primary even when it is sent through select(). */
    private const string WRITES = '/^\s*(?:with\b.*\b(?:insert|update|delete|merge)\b|insert\b|update\b|delete\b|merge\b|call\b)'
        .'|\bfor\s+(?:no\s+key\s+)?(?:update|share)\b|\bfor\s+key\s+share\b|pg_(?:try_)?advisory|\bnextval\s*\(|\bsetval\s*\(/is';

    private const string WRITTEN = '(?:insert\s+into|update|delete\s+from|merge\s+into)\s+(?:only\s+)?"?([a-z_][a-z0-9_]*)';

    /** Kept statements of a session, at most; the ones used longest ago go first. */
    private const int KEPT = 100;

    /**
     * How old a plan may get. It is made for the table as it was: an empty one is read from end to end, and this month's part of a
     * table is empty until its first day. PostgreSQL plans anew once it has counted the rows again, a minute or more later.
     */
    private const int KEPT_SECONDS = 30;

    /** @var array<string, array{PDOStatement, int}> with the time it was prepared */
    private array $kept = [];

    /** The session the kept statements belong to. */
    private ?PDO $keptOn = null;

    /** @var list<string>|null the tenant settings the session has; null: not known */
    private ?array $settings = null;

    private ?PDO $settingsOn = null;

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

    /**
     * Runs a statement that this session prepares once, on the primary (Kept says for which).
     *
     * @param  list<mixed>  $bindings
     * @param  string  $for  a plan of its own for each of these (Kept::selectFor)
     * @return list<\stdClass>
     */
    public function selectKept(string $query, array $bindings = [], string $for = ''): array
    {
        $rows = $this->run($query, $bindings, function (string $query, array $bindings) use ($for): array {
            if ($this->pretending()) {
                return [];
            }
            $statement = $this->executeKept($query, $bindings, $for);
            $rows = array_values($statement->fetchAll(PDO::FETCH_OBJ));
            $statement->closeCursor(); // the statement stays, its rows don't

            return $rows;
        });
        if ($rows !== []) {
            Live::wrote(self::written($query)); // as select() does: nothing for one that only reads
        }

        return $rows;
    }

    /**
     * The same for a statement that returns nothing.
     *
     * @param  list<mixed>  $bindings
     * @param  string  $for  a plan of its own for each of these (Kept::affectFor)
     * @return int the rows it changed
     */
    public function affectKept(string $query, array $bindings = [], string $for = ''): int
    {
        $changed = $this->run($query, $bindings, function (string $query, array $bindings) use ($for): int {
            if ($this->pretending()) {
                return 0;
            }
            $count = $this->executeKept($query, $bindings, $for)->rowCount();
            $this->recordsHaveBeenModified($count > 0);

            return $count;
        });
        if ($changed > 0) {
            Live::wrote(self::written($query));
        }

        return $changed;
    }

    /** @param array<array-key, mixed> $bindings */
    private function executeKept(string $query, array $bindings, string $for = '', bool $again = false): PDOStatement
    {
        $pdo = $this->getPdo();
        if ($pdo !== $this->keptOn) {
            [$this->kept, $this->keptOn] = [[], $pdo];
        }
        $key = $for.'|'.$query;
        [$statement, $since] = $this->kept[$key] ?? [null, 0];
        unset($this->kept[$key]);
        if ($statement === null || hrtime(true) - $since > self::KEPT_SECONDS * 1_000_000_000) {
            [$statement, $since] = [$pdo->prepare($query, [Pgsql::ATTR_DISABLE_PREPARES => false]), hrtime(true)];
        }
        $this->kept[$key] = [$statement, $since]; // last used, last to go
        if (count($this->kept) > self::KEPT) {
            array_shift($this->kept);
        }
        $this->bindValues($statement, $this->prepareBindings($bindings));
        try {
            $statement->execute();
        } catch (PDOException $e) {
            unset($this->kept[$key]);
            // "cached plan must not change result type": a migration changed a column it returns, perhaps other statements', too. Prepared again
            // they are good; inside a transaction that has to wait for the next try
            if ($e->getCode() === '0A000') {
                $this->kept = [];
                if (! $again && ! $pdo->inTransaction()) {
                    return $this->executeKept($query, $bindings, $for, again: true);
                }
            }

            throw $e;
        }

        return $statement;
    }

    /**
     * Does the session have these tenant settings already? Only when they were the last ones set, on this very session and outside
     * a transaction (a rollback takes a setting back), so when in doubt: no.
     *
     * @param  list<string>  $settings
     */
    public function holds(array $settings): bool
    {
        return $this->settings === $settings && $this->settingsOn !== null && $this->settingsOn === $this->getRawPdo() && ! $this->hasReadReplica();
    }

    /** @param list<string>|null $settings what was just set; null: about to be told, so nothing is known */
    public function nowHolds(?array $settings): void
    {
        $pdo = $this->getRawPdo();
        [$this->settings, $this->settingsOn] = $settings !== null && $pdo instanceof PDO && ! $pdo->inTransaction() && ! $this->pretending() ? [$settings, $pdo] : [null, null];
    }

    /**
     * A closed session takes what belongs to it along: a statement that is kept would hold it open.
     *
     * @param  PDO|(Closure(): PDO)|null  $pdo
     */
    public function setPdo($pdo)
    {
        $this->kept = [];
        $this->settings = null;
        $this->keptOn = $this->settingsOn = null;

        return parent::setPdo($pdo);
    }
}
