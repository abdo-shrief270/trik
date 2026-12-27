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
        $this->sync();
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
        $this->set($workspaceId);

        try {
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
        $this->sync();

        try {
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
        foreach (array_keys($this->carrying) as $name) {
            if (! $this->carries($name) && isset($open[$name])) {
                $this->applyBindings($open[$name], $this->bindingsFor(null, []));
            }
            unset($this->carrying[$name]);
        }

        foreach ($this->targets() as $name) {
            if (isset($open[$name])) {
                $this->apply($open[$name]);
            }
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
     * is open (one that opens later gets them from applyToPdo(), on ReadConnectionEstablished).
     */
    public function apply(Connection $connection): void
    {
        $this->applyBindings($connection, $this->bindings());
        if ($this->isActive()) {
            $this->carrying[(string) $connection->getName()] = true;
        }
    }

    /** For a replica connection that just opened (it is not the primary's PDO, so statement() can't reach it). */
    public function applyToPdo(PDO $pdo): void
    {
        $pdo->prepare(self::SQL)->execute($this->bindings());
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
            $connection->nowHolds(null); // whatever happens from here on (a listener of the query fails, too): not what it had before
        }
        $connection->statement(self::SQL, $bindings);
        if ($ours) {
            $connection->nowHolds($bindings);
        }

        $read = $connection->getRawReadPdo();
        if ($read instanceof PDO && $read !== $connection->getRawPdo()) {
            $read->prepare(self::SQL)->execute($bindings);
        }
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
