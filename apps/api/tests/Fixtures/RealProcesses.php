<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Support\Sharding\Shards;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A workspace that processes of their own can see, and those processes: a request or a worker to kill, a worker that goes on, a command as the
 * scheduler runs it. The rows are committed through the owner's connection, outside the test's transaction: end() removes them, so call it in afterEach.
 */
final class RealProcesses
{
    public readonly string $ws;

    public readonly string $queue;

    private readonly string $org;

    private readonly string $shard;

    /** @var list<resource> */
    private array $processes = [];

    public function __construct()
    {
        [$this->org, $this->ws] = [(string) Str::uuid7(), (string) Str::uuid7()];
        $shard = config('shards.placement') ?? app(Shards::class)->ids()[0];
        $this->shard = app(Shards::class)->owner($shard);
        foreach (array_unique(['owner', $this->shard]) as $name) {
            DB::connection($name)->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Killed', 'created_at' => now(), 'updated_at' => now()]);
            DB::connection($name)->table('workspaces')->insert(['id' => $this->ws, 'organization_id' => $this->org, 'name' => 'Killed', 'slug' => 'killed-'.$this->ws, 'shard' => $shard, 'created_at' => now(), 'updated_at' => now()]);
        }
        config(['cache.default' => 'redis']);
        app()->forgetInstance('cache.store');
        app()->forgetInstance(Repository::class);
        $this->queue = useRedisQueue();
    }

    /** The workspace's shard, past the row-level security. */
    public function db(): Connection
    {
        return DB::connection($this->shard);
    }

    /**
     * Runs $code in the app, in a process of its own; `$argv[1]` and on are $args.
     *
     * @return array{0: resource, 1: resource} the process and its output
     */
    public function start(string $code, string ...$args): array
    {
        $process = proc_open([PHP_BINARY, '-r', "require 'vendor/autoload.php'; (\$app = require 'bootstrap/app.php')->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();".$code, '--', ...$args],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(),
            [...getenv(), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'redis', 'WHATSAPP_QUEUE' => $this->queue, 'REDIS_QUEUE' => $this->queue]);
        if ($process === false) {
            throw new RuntimeException('No process.');
        }
        $this->processes[] = $process;

        return [$process, $pipes[1]];
    }

    /** `queue:work`, until end(). */
    public function worker(): void
    {
        $this->start("Illuminate\\Support\\Facades\\Artisan::call('queue:work', ['connection' => 'redis', '--queue' => \$argv[1], '--sleep' => 0.1, '--max-time' => 60]);", $this->queue);
    }

    /** What a command says when the scheduler runs it. */
    public function artisan(string $command): string
    {
        [, $says] = $this->start('exit(Illuminate\\Support\\Facades\\Artisan::call($argv[1], [], new Symfony\\Component\\Console\\Output\\StreamOutput(STDOUT)));', $command);

        return (string) stream_get_contents($says);
    }

    /** @param resource $process */
    public static function kill(mixed $process): void
    {
        posix_kill(proc_get_status($process)['pid'], SIGKILL);
    }

    public function end(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
        Queue::connection('redis')->getConnection()->del("queues:{$this->queue}", "queues:{$this->queue}:notify", "queues:{$this->queue}:delayed", "queues:{$this->queue}:reserved");
        foreach (array_unique(['owner', $this->shard]) as $name) {
            DB::connection($name)->table('workspaces')->where('id', $this->ws)->delete(); // cascades
            DB::connection($name)->table('workspaces_organizations')->where('id', $this->org)->delete();
        }
    }
}
