<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use PDO;
use Pdo\Pgsql;
use Throwable;

/**
 * Wakes the drain for what `message-writer` stores (ADR 0017). Its insert names each workspace on the channel
 * whatsapp_webhooks when it commits; this command listens on every shard and queues the drain job, which is unique per
 * workspace as for a delivery Laravel stored itself. Whenever it starts, or its connection is a new one, it asks for the
 * workspaces that are waiting: nobody listened until then. What it still misses, `whatsapp:sweep` finds within minutes.
 *
 * Runs all the time, in a container of its own; ends after --max-time and is started again.
 */
final class WakeCommand extends Command
{
    protected $signature = 'whatsapp:wake {--max-time=3600 : End after this many seconds}';

    protected $description = 'Listen for stored WhatsApp deliveries and wake the drain jobs';

    private const string CHANNEL = 'whatsapp_webhooks';

    /** A connection that died tells nobody: ask it now and then. */
    private const int PING_SECONDS = 10;

    /** @var array<string, PDO> the sessions that listen */
    private array $sessions = [];

    /** @var array<string, float> */
    private array $pinged = [];

    private bool $stop = false;

    public function handle(Shards $shards, TenantContext $context): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stop = true;
        });
        $ends = microtime(true) + (float) $this->option('max-time');
        $connections = array_values(array_unique(array_map($shards->app(...), $shards->ids())));
        $wait = intdiv(500, count($connections)); // several databases are asked in turn: half a second for all of them
        $away = [];

        while (! $this->stop && microtime(true) < $ends) {
            foreach ($connections as $connection) {
                try {
                    $workspaces = $this->stored($connection, $wait);
                    unset($away[$connection]);
                } catch (Throwable $e) {
                    unset($this->sessions[$connection]);
                    if (! isset($away[$connection])) { // once per outage, not once per try
                        report($e);
                        $away[$connection] = true;
                    }
                    usleep(500_000);

                    continue;
                }
                foreach ($workspaces as $id) {
                    $this->wake($context, $id);
                }
            }
        }

        return self::SUCCESS;
    }

    /** @return list<string> workspaces with something to drain */
    private function stored(string $connection, int $wait): array
    {
        $db = DB::connection($connection);
        if (microtime(true) - ($this->pinged[$connection] ?? 0) > self::PING_SECONDS) {
            $db->selectFromWriteConnection('select 1'); // Laravel opens a new session if this one is dead
            $this->pinged[$connection] = microtime(true);
        }
        $pdo = $db->getPdo();
        if (($this->sessions[$connection] ?? null) !== $pdo) {
            $db->statement('listen '.self::CHANNEL);
            $this->sessions[$connection] = $pdo;

            return array_map(fn (mixed $row): string => (string) $row->id, array_values($db->selectFromWriteConnection('select id from whatsapp_ingest_waiting() as id')));
        }

        $asked = microtime(true);
        $ids = [];
        while (is_array($note = self::next($pdo, $ids === [] ? $wait : 0))) { // the first one, then all that came with it
            $ids[(string) ($note['payload'] ?? '')] = true;
        }
        if ($ids === [] && microtime(true) - $asked < $wait / 2000) {
            $this->pinged[$connection] = 0; // back too early: a dead connection doesn't wait
            usleep($wait * 500);
        }

        return array_values(array_filter(array_map(strval(...), array_keys($ids)), Str::isUuid(...)));
    }

    /** @return array<array-key, mixed>|false */
    private static function next(PDO $pdo, int $wait): array|false
    {
        return $pdo instanceof Pgsql ? $pdo->getNotify(PDO::FETCH_ASSOC, $wait) : $pdo->pgsqlGetNotify(PDO::FETCH_ASSOC, $wait);
    }

    private function wake(TenantContext $context, string $workspaceId): void
    {
        try {
            // a statement: PendingDispatch queues on destruction, which must happen inside the workspace
            $context->run($workspaceId, function () use ($workspaceId): void {
                ProcessWebhookEvents::dispatch($workspaceId);
            });
        } catch (Throwable $e) {
            report($e); // the queue is down: the deliveries are stored, the sweep wakes them
        }
    }
}
