<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Support\Database\TrikPostgresConnection;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Holds the active workspace for this request or job.
 *
 * Two layers use it:
 *  1. Eloquent: the WorkspaceScope global scope filters by it (and throws when it is empty).
 *  2. PostgreSQL: it is mirrored into the session settings the row-level security policies read:
 *     app.workspace_id (writes) and app.workspace_ids (reads). With nothing set, policies match no rows.
 *
 * Two modes:
 *  - one workspace (set / run): read and write that workspace;
 *  - read-only across several workspaces (runReadOnly), for organization reports (ADR 0012):
 *    reads cover the list, writes are refused by Eloquent (require() throws) and by RLS.
 */
final class TenantContext
{
    public const SETTING = 'app.workspace_id';

    public const READ_SETTING = 'app.workspace_ids';

    private ?string $workspaceId = null;

    /** @var list<string> */
    private array $readable = [];

    /** The shard of the active workspace(s) (ADR 0015), or null when none is active. */
    private ?int $shard = null;

    /** @var array<string, true> connections whose sessions may still hold a workspace (cleared when left) */
    private array $carrying = [];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Shards $shards,
        private readonly ShardDirectory $directory,
    ) {}

    /** The active workspace's shard (null when none is active). */
    public function shard(): ?int
    {
        return $this->shard;
    }

    public function id(): ?string
    {
        return $this->workspaceId;
    }

    public function has(): bool
    {
        return $this->workspaceId !== null;
    }

    /** True when a workspace or a read-only set of workspaces is active. */
    public function isActive(): bool
    {
        return $this->readable !== [];
    }

    /** @return list<string> workspaces that can be read right now */
    public function readable(): array
    {
        return $this->readable;
    }

    public function isReadOnly(): bool
    {
        return $this->workspaceId === null && $this->readable !== [];
    }

    public function require(): string
    {
        return $this->workspaceId ?? throw MissingWorkspaceContext::make();
    }

    public function set(string $workspaceId): void
    {
        if (! Str::isUuid($workspaceId)) {
            throw new InvalidArgumentException('Workspace id must be a UUID.');
        }

        $shard = $this->directory->of($workspaceId);
        $this->workspaceId = $workspaceId;
        $this->readable = [$workspaceId];
        $this->shard = $shard;

        try {
            $this->sync();
        } catch (Throwable $e) {
            // the database is away: in no workspace at all, so whoever goes on is refused and doesn't work in one that was never entered
            rescue($this->forget(...), report: false);

            throw $e;
        }
    }

    public function forget(): void
    {
        $this->workspaceId = null;
        $this->readable = [];
        $this->shard = null;
        $this->sync();
    }

    /**
     * Runs the callback inside a workspace and restores whatever was active before.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(string $workspaceId, callable $callback): mixed
    {
        $previous = [$this->workspaceId, $this->readable, $this->shard];

        try {
            $this->set($workspaceId); // inside: also when it fails, the caller is in the workspace it came from

            return $callback();
        } finally {
            $this->restore($previous);
        }
    }

    /**
     * Read-only across several workspaces (the caller decides which: only ones the viewer belongs to).
     *
     * @template T
     *
     * @param  list<string>  $workspaceIds
     * @param  callable(): T  $callback
     * @return T
     */
    public function runReadOnly(array $workspaceIds, callable $callback): mixed
    {
        foreach ($workspaceIds as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Workspace ids must be UUIDs.');
            }
        }

        if ($workspaceIds === []) {
            throw MissingWorkspaceContext::make();
        }

        // an organization's workspaces share a shard (ShardDirectory::place): one query reads them all
        $shards = array_values(array_unique(array_map(fn (string $id): int => $this->directory->of($id), $workspaceIds)));
        if (count($shards) > 1) {
            throw new InvalidArgumentException('Workspaces read together must live on one shard, these are on '.implode(', ', $shards).'.');
        }

        $previous = [$this->workspaceId, $this->readable, $this->shard];
        $this->workspaceId = null;
        $this->readable = array_values(array_unique($workspaceIds));
        $this->shard = $shards[0];

        try {
            $this->sync();

            return $callback();
        } finally {
            $this->restore($previous);
        }
    }

    /** @param array{0: string|null, 1: list<string>, 2: int|null} $state */
    private function restore(array $state): void
    {
        [$this->workspaceId, $this->readable, $this->shard] = $state;
        $this->sync();
    }

    /**
     * Routes and pushes the current value (ADR 0015):
     *  - with several databases, the default connection becomes the active workspace's shard (the catalog when none
     *    is active), so tenant models and queries reach it without naming it;
     *  - the settings row-level security reads go to every connection that carries them (the catalog's, for
     *    membership and permissions, and the shard's), and are cleared from any connection left behind.
     * Connections not open yet get them when they open (the ConnectionEstablished listeners).
     */
    private function sync(): void
    {
        if (! $this->shards->isSingle()) {
            $this->db->setDefaultConnection($this->shard !== null ? $this->shards->app($this->shard) : $this->shards->catalog());
        }

        $open = $this->db->getConnections();
        $failed = null;
        foreach (array_keys($this->carrying) as $name) {
            if (! $this->carries($name) && isset($open[$name])) {
                try {
                    $this->applyBindings($open[$name], $this->bindingsFor(null, []));
                } catch (Throwable $e) {
                    $failed ??= $e;
                    if ($open[$name]->transactionLevel() > 0) {
                        continue; // its transaction is broken and still to be ended: cleared the next time
                    }
                }
            }
            unset($this->carrying[$name]);
        }

        foreach ($this->targets() as $name) {
            if (isset($open[$name])) {
                try {
                    $this->apply($open[$name]);
                } catch (Throwable $e) {
                    $failed ??= $e;
                }
            }
        }
        if ($failed !== null) { // only now: a database that is away must not leave the others in the workspace before
            throw $failed;
        }
    }

    /** True when this connection's sessions must hold the active workspace (the listeners ask on connect). */
    public function carries(string $connection): bool
    {
        return in_array($connection, $this->targets(), true);
    }

    /** @return list<string> */
    private function targets(): array
    {
        if ($this->shards->isSingle()) {
            return array_values(array_unique([$this->db->getDefaultConnection(), $this->shards->catalog()]));
        }

        return array_values(array_unique([
            $this->shards->catalog(),
            ...($this->shard !== null ? [$this->shards->app($this->shard)] : []),
        ]));
    }

    /**
     * Writes the settings into the connection's sessions: the primary's, and the read replica's when it has one and it
     * is open (one that opens later gets them from applyToRead(), on ReadConnectionEstablished).
     */
    public function apply(Connection $connection): void
    {
        if ($this->isActive()) {
            $this->carrying[(string) $connection->getName()] = true;
        }
        $this->applyBindings($connection, $this->bindings());
    }

    /** For a replica connection that just opened (it is not the primary's PDO, so statement() can't reach it). */
    public function applyToRead(Connection $connection, PDO $pdo): void
    {
        try {
            $pdo->prepare(self::SQL)->execute($this->bindings());
        } catch (Throwable $e) {
            self::giveUp($connection);

            throw $e;
        }
    }

    private const string SQL = 'select set_config(?, ?, false), set_config(?, ?, false)';

    /** @param list<string> $bindings */
    private function applyBindings(Connection $connection, array $bindings): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $ours = $connection instanceof TrikPostgresConnection;
        if ($ours && $connection->holds($bindings)) {
            return; // a job runs inside the workspace the queue opened for it, and so on: nothing to say
        }
        if ($ours) {
            $connection->nowHolds(null); // whatever happens from here on: not what it had before
        }
        $failed = null;
        try {
            $connection->statement(self::SQL, $bindings);
            if ($ours) {
                $connection->nowHolds($bindings);
            }
        } catch (Throwable $e) {
            if (self::giveUp($connection)) {
                throw $e;
            }
            // In a transaction. If it was not PostgreSQL that failed, it is told directly. If it was, nothing runs in this transaction any more,
            // and its end brings back the workspace it began in
            $pdo = $connection->getRawPdo();
            rescue(fn (): bool => $pdo instanceof PDO && $pdo->prepare(self::SQL)->execute($bindings), report: false);
            $failed = $e;
        }

        $read = $connection->getRawReadPdo(); // also after a failure: the replica's session has no part in the transaction, and nothing brings it back
        if ($read instanceof PDO && $read !== $connection->getRawPdo()) {
            try {
                $read->prepare(self::SQL)->execute($bindings);
            } catch (Throwable $e) {
                self::giveUp($connection) || $connection->setReadPdo(null); // the primary answers instead
                $failed ??= $e;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * The database is away, or starts again. Kept, a connection that wasn't open yet would open for the next statement without being announced: a
     * session without its workspace, whose reads find nothing and whose writes match no row, and nobody hears of it. Given up, it is announced again.
     * One that is in a transaction is Laravel's to end: then false.
     */
    private static function giveUp(Connection $connection): bool
    {
        if ($connection->transactionLevel() > 0 && $connection->getRawPdo() instanceof PDO) {
            return false;
        }
        $connection->disconnect();

        return true;
    }

    /** @return list<string> */
    private function bindings(): array
    {
        return $this->bindingsFor($this->workspaceId, $this->readable);
    }

    /**
     * @param  list<string>  $readable
     * @return list<string>
     */
    private function bindingsFor(?string $workspaceId, array $readable): array
    {
        return [self::SETTING, $workspaceId ?? '', self::READ_SETTING, implode(',', $readable)];
    }
}
