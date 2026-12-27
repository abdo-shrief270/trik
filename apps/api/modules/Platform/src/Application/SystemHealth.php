<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Queue\CampaignQueue;
use App\Support\Queue\LongQueue;
use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Modules\Platform\Application\Alerts\GoServicesSource;
use stdClass;
use Throwable;

/**
 * The system at a glance (#425, ADR 0013 §8): queues, the scheduler, webhook backlog, Postgres, Redis, disk and
 * Centrifugo. Counts, sizes, ids and durations only: never a payload, a query's text or a customer's data. Each part
 * that can't be read says so (`null`) instead of failing the page.
 */
final class SystemHealth
{
    /** A scheduled task is overdue once it is this late. */
    public const int GRACE_SECONDS = 120;

    /** queues[].failed counts the last 24 hours' failures up to this many (the total kept: failed_jobs_watch) */
    public const int FAILED_CAP = 100_000;

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $queues = $this->queues();
        $redis = $this->redisInstances($queues);
        $queueRedis = $redis[0];

        return [
            'at' => now()->toIso8601String(),
            'queues' => [...$queues, ...($this->safely(fn (): array => $this->redpanda()) ?? [])],
            'scheduler' => $this->scheduler(),
            'webhooks' => $this->webhooks(),
            'postgres' => $this->safely(fn (): array => $this->postgres()),
            // the queue instance, as before the split (#361): kept for older readers
            'redis' => $queueRedis['reachable'] ? [
                'used_bytes' => $queueRedis['used_bytes'], 'peak_bytes' => $queueRedis['peak_bytes'], 'max_bytes' => $queueRedis['max_bytes'],
                'clients' => $queueRedis['clients'], 'version' => $queueRedis['version'],
            ] : null,
            'redis_instances' => $redis,
            'disk' => $this->safely(fn (): array => $this->disk()),
            'centrifugo' => $this->safely(fn (): ?array => $this->centrifugo()),
            // the watch's last stored reading (platform:watch); never measured here
            'failed_jobs_watch' => $this->safely(fn (): ?array => app(PlatformAlerts::class)->failedJobsSnapshot()),
            // the other signals' stored states (queue lag, webhook backlog, late tasks, backups, Redis memory)
            'alerts' => $this->safely(fn (): array => app(PlatformAlerts::class)->snapshot()) ?? [],
            // each connected number's state at WhatsApp, as last checked (ui-refresh H11); the worst first
            'numbers' => $this->safely(fn (): array => $this->numbers()),
        ];
    }

    /** How many numbers the health page lists at most, the worst first; `totals` counts every number read. */
    public const int NUMBERS_LISTED = 200;

    /** How many numbers are read per shard (the function's own limit), so the totals aren't cut at the list's length. */
    public const int NUMBERS_READ = 1000;

    /**
     * The provider's state of every connected number (quality, messaging tier, account and name status, when it was
     * last checked and the last check's error), from admin_number_health() on every shard; lab numbers and lab
     * workspaces left out. Never a message or a customer.
     *
     * @return array{totals: array<string, int>, items: list<array<string, mixed>>}
     */
    private function numbers(): array
    {
        $rows = app(ShardRouter::class)->all(fn (Connection $db): array => $db->select('select * from admin_number_health(?)', [self::NUMBERS_READ]));
        $names = Catalog::table('workspaces')->whereIn('id', array_values(array_unique(array_map(fn (stdClass $r): string => (string) $r->workspace_id, $rows))))->pluck('name', 'id');
        $totals = ['green' => 0, 'yellow' => 0, 'red' => 0, 'unknown' => 0, 'check_failed' => 0];
        $items = [];
        foreach ($rows as $r) {
            $quality = match (strtoupper((string) $r->quality_rating)) {
                'GREEN', 'HIGH' => 'green', 'YELLOW', 'MEDIUM' => 'yellow', 'RED', 'LOW' => 'red', default => 'unknown',
            };
            $totals[$quality]++;
            if ($r->health_error !== null) {
                $totals['check_failed']++;
            }
            $items[] = [
                'number_id' => (string) $r->number_id, 'workspace_id' => (string) $r->workspace_id,
                'workspace_name' => isset($names[(string) $r->workspace_id]) ? (string) $names[(string) $r->workspace_id] : null,
                'provider' => (string) $r->provider, 'display_phone_number' => $r->display_phone_number !== null ? (string) $r->display_phone_number : null,
                'label' => $r->label !== null ? (string) $r->label : null, 'quality' => $quality,
                'messaging_tier' => $r->messaging_tier !== null ? (string) $r->messaging_tier : null,
                'throughput_level' => $r->throughput_level !== null ? (string) $r->throughput_level : null,
                'name_status' => $r->name_status !== null ? (string) $r->name_status : null,
                'account_status' => $r->account_status !== null ? (string) $r->account_status : null,
                'checked_at' => $r->health_checked_at !== null ? Carbon::parse((string) $r->health_checked_at)->utc()->toIso8601String() : null,
                'check_error' => $r->health_error !== null ? (string) $r->health_error : null,
            ];
        }
        $rank = ['red' => 0, 'yellow' => 1, 'unknown' => 2, 'green' => 3];
        usort($items, fn (array $a, array $b): int => [$rank[$a['quality']], $a['check_error'] === null] <=> [$rank[$b['quality']], $b['check_error'] === null]);

        return ['totals' => $totals, 'items' => array_slice($items, 0, self::NUMBERS_LISTED)];
    }

    /**
     * What waits in Redpanda (ADR 0017), as rows beside the queues: platform:watch's last reading, never measured here.
     * `oldest_pending_at` is since when it hasn't caught up; `failed` the records put aside in the last 24 hours.
     *
     * @return list<array<string, mixed>>
     */
    private function redpanda(): array
    {
        $source = app(GoServicesSource::class);
        $lanes = array_values(array_filter($source->keys(), fn (string $key): bool => str_starts_with($key, 'go.waiting.')));
        if ($lanes === []) {
            return [];
        }
        $readings = Catalog::table('platform_alerts')->whereIn('key', [...$lanes, 'go.dead'])->pluck('last_reading', 'key')->map(fn (mixed $json): mixed => json_decode((string) $json, true));

        return array_map(function (string $key) use ($readings): array {
            $lane = substr($key, strlen('go.waiting.'));
            $r = $readings[$key] ?? [];

            return [
                'name' => "redpanda:{$lane}", 'pending' => isset($r['pending']) ? (int) $r['pending'] : null, 'delayed' => null, 'reserved' => null,
                'oldest_pending_at' => isset($r['since']) ? Carbon::createFromTimestamp((int) $r['since'])->toIso8601String() : null,
                'failed' => (int) ($readings['go.dead']['topics'][GoServicesSource::LANES[$lane][0]]['count'] ?? 0),
            ];
        }, $lanes);
    }

    /** @return list<string> the queues the workers serve, where nothing should wait long (not `long`, whose jobs take minutes) */
    public static function queueNames(): array
    {
        return array_values(array_unique(array_filter([
            'default', (string) config('trik.lab.queue', 'default'), (string) config('whatsapp.queue', 'default'),
        ])));
    }

    /** @return list<array<string, mixed>> */
    private function queues(): array
    {
        // failed in the last 24 hours, counted up to FAILED_CAP: never a count over the whole table (it can hold millions)
        $failed = [];
        $rows = Catalog::select(
            'select queue, count(*) as n from (select queue from failed_jobs where failed_at >= ? order by failed_at desc limit ?) r group by queue',
            [now()->utc()->subDay()->format('Y-m-d H:i:s'), self::FAILED_CAP + 1],
        );
        foreach ($rows as $r) {
            /** @var stdClass $r */
            $failed[(string) $r->queue] = (int) $r->n;
        }

        $rows = array_map(function (string $name) use ($failed): array {
            $row = ['name' => $name, 'pending' => null, 'delayed' => null, 'reserved' => null, 'oldest_pending_at' => null, 'failed' => (int) ($failed[$name] ?? 0)];
            try {
                $q = Queue::connection();
                if (method_exists($q, 'pendingSize')) {
                    $oldest = $q->creationTimeOfOldestPendingJob($name);
                    $row = [...$row, 'pending' => (int) $q->pendingSize($name), 'delayed' => (int) $q->delayedSize($name), 'reserved' => (int) $q->reservedSize($name),
                        'oldest_pending_at' => $oldest !== null ? Carbon::createFromTimestamp((int) $oldest)->toIso8601String() : null];
                }
            } catch (Throwable $e) {
                report($e);
            }

            return $row;
        }, array_values(array_unique([...self::queueNames(), LongQueue::name()])));

        // campaigns wait behind all of these, each in a queue of its own (CampaignQueue): one row for all of them. How long they
        // have waited says nothing: they take turns for as long as a campaign lasts
        $lanes = array_filter($failed, fn (string $name): bool => str_starts_with($name, CampaignQueue::PREFIX), ARRAY_FILTER_USE_KEY);
        $sizes = $this->safely(fn (): array => app(CampaignQueue::class)->sizes()) ?? ['pending' => null, 'delayed' => null, 'reserved' => null];

        return [...$rows, ['name' => 'campaigns', ...$sizes, 'oldest_pending_at' => null, 'failed' => array_sum($lanes)]];
    }

    /** @return list<array<string, mixed>> */
    private function scheduler(): array
    {
        return array_values(Catalog::table('platform_schedule_runs')->orderBy('task')->get()->map(fn (stdClass $r): array => [
            'task' => (string) $r->task,
            'expression' => (string) $r->expression,
            'started_at' => self::iso($r->started_at),
            'finished_at' => self::iso($r->finished_at),
            'runtime_ms' => $r->runtime_ms !== null ? (int) $r->runtime_ms : null,
            'failed' => (bool) $r->failed,
            'next_due_at' => self::iso($r->next_due_at),
            'overdue' => $r->next_due_at !== null && Carbon::parse((string) $r->next_due_at)->addSeconds(self::GRACE_SECONDS)->isPast(),
        ])->all());
    }

    /** @return array{totals: list<array<string, mixed>>, workspaces: list<array<string, mixed>>} */
    private function webhooks(): array
    {
        // each shard's backlog (ADR 0015); the names from the catalog
        $rows = app(ShardRouter::class)->all(fn (Connection $db): array => $db->select('select * from admin_webhook_backlog()'));
        $names = Catalog::table('workspaces')->whereIn('id', array_values(array_unique(array_map(fn (stdClass $r): string => (string) $r->workspace_id, $rows))))->pluck('name', 'id');
        foreach ($rows as $r) {
            $r->workspace_name = $names[(string) $r->workspace_id] ?? null;
        }
        $totals = [];
        foreach ($rows as $r) {
            $key = "{$r->source}/{$r->provider}";
            $totals[$key] ??= ['source' => (string) $r->source, 'provider' => (string) $r->provider, 'pending' => 0, 'parked' => 0, 'oldest_at' => null];
            $totals[$key]['pending'] += (int) $r->pending;
            $totals[$key]['parked'] += (int) $r->parked;
            $oldest = self::iso($r->oldest_at);
            if ($oldest !== null && ($totals[$key]['oldest_at'] === null || $oldest < $totals[$key]['oldest_at'])) {
                $totals[$key]['oldest_at'] = $oldest;
            }
        }
        usort($rows, fn (stdClass $a, stdClass $b): int => ($b->pending + $b->parked) <=> ($a->pending + $a->parked));

        return [
            'totals' => array_values($totals),
            'workspaces' => array_map(fn (stdClass $r): array => [
                'workspace_id' => (string) $r->workspace_id, 'workspace_name' => $r->workspace_name !== null ? (string) $r->workspace_name : null,
                'source' => (string) $r->source, 'provider' => (string) $r->provider,
                'pending' => (int) $r->pending, 'parked' => (int) $r->parked, 'oldest_at' => self::iso($r->oldest_at),
            ], array_slice($rows, 0, 20)),
        ];
    }

    /** @return array<string, mixed> */
    private function postgres(): array
    {
        /** @var array{by_state: array<string, int>, max_connections: int, size_bytes: int, longest_active_seconds: list<int>} $a */
        $a = json_decode((string) DB::scalar('select admin_pg_activity()'), true);
        $slow = DB::select('select * from admin_slow_queries(5)');

        return [
            'connections' => array_sum($a['by_state']), 'by_state' => $a['by_state'], 'max_connections' => $a['max_connections'],
            'size_bytes' => $a['size_bytes'], 'longest_active_seconds' => $a['longest_active_seconds'],
            'slow_queries' => DB::scalar("select exists (select 1 from pg_extension where extname = 'pg_stat_statements')")
                ? array_map(fn (stdClass $s): array => ['query' => (string) $s->query, 'calls' => (int) $s->calls, 'mean_ms' => round((float) $s->mean_ms, 1), 'total_ms' => round((float) $s->total_ms)], $slow)
                : null,
        ];
    }

    /**
     * The two Redis roles (#361): the queue instance (queues, sessions, locks, rate limits, idempotency: must never
     * lose a key) and the cache instance (may evict). Either unreadable is `down`: the cache may lose keys (it
     * rebuilds), but workspace requests still need it to answer (`WorkspaceStatus`, until #514 adds a database
     * fallback). A full cache instance is only `degraded`. With one Redis both are the same server (`shared`).
     *
     * @param  list<array<string, mixed>>  $queues
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function redisInstances(array $queues): array
    {
        $queueConnection = (string) config('queue.connections.redis.connection', 'default');
        $cacheConnection = (string) config('cache.stores.redis.connection', 'cache');

        $queue = $this->redisInstance('queue', $queueConnection);
        $pending = array_filter(array_column($queues, 'pending'), fn (mixed $n): bool => $n !== null);
        $oldest = array_filter(array_column($queues, 'oldest_pending_at'), fn (mixed $at): bool => $at !== null);
        $queue['pending'] = $pending !== [] ? array_sum($pending) : null;
        $queue['oldest_pending_at'] = $oldest !== [] ? min($oldest) : null;
        $queue['state'] = match (true) {
            ! $queue['reachable'] => 'down',
            $queue['aof_enabled'] !== true || $queue['aof_last_write_status'] !== 'ok' || $queue['policy'] !== 'noeviction'
                || $queue['evicted_keys'] > 0 || self::fill($queue) >= 0.9 => 'degraded',
            default => 'ok',
        };

        $cache = $this->redisInstance('cache', $cacheConnection);
        $cache['shared'] = self::server($cacheConnection) === self::server($queueConnection);
        $cache['pending'] = null;
        $cache['oldest_pending_at'] = null;
        $cache['state'] = match (true) {
            ! $cache['reachable'] => 'down',
            self::fill($cache) >= 0.95 => 'degraded',
            default => 'ok',
        };
        $queue['shared'] = $cache['shared'];

        return [$queue, $cache];
    }

    /** @return array<string, mixed> */
    private function redisInstance(string $role, string $connection): array
    {
        $row = ['role' => $role, 'state' => 'down', 'reachable' => false, 'shared' => false, 'used_bytes' => null, 'peak_bytes' => null,
            'max_bytes' => null, 'policy' => null, 'aof_enabled' => null, 'aof_last_write_status' => null, 'evicted_keys' => null,
            'clients' => null, 'version' => null];
        try {
            $info = $this->flatten((array) Redis::connection($connection)->command('info'));
        } catch (Throwable $e) {
            report($e);

            return $row;
        }

        return [...$row,
            'reachable' => true,
            'used_bytes' => (int) ($info['used_memory'] ?? 0),
            'peak_bytes' => (int) ($info['used_memory_peak'] ?? 0),
            'max_bytes' => (int) ($info['maxmemory'] ?? 0),
            'policy' => isset($info['maxmemory_policy']) ? (string) $info['maxmemory_policy'] : null,
            'aof_enabled' => isset($info['aof_enabled']) ? (string) $info['aof_enabled'] === '1' : null,
            'aof_last_write_status' => isset($info['aof_last_write_status']) ? (string) $info['aof_last_write_status'] : null,
            'evicted_keys' => (int) ($info['evicted_keys'] ?? 0),
            'clients' => (int) ($info['connected_clients'] ?? 0),
            'version' => isset($info['redis_version']) ? (string) $info['redis_version'] : null,
        ];
    }

    /** @param array<string, mixed> $instance memory used over maxmemory, 0 without a limit */
    private static function fill(array $instance): float
    {
        $max = (int) ($instance['max_bytes'] ?? 0);

        return $max > 0 ? (int) $instance['used_bytes'] / $max : 0.0;
    }

    /** Where a Redis connection points (the database number aside): two roles on one server share its memory. */
    public static function server(string $connection): string
    {
        $c = (array) config("database.redis.{$connection}");
        $url = is_string($c['url'] ?? null) && $c['url'] !== '' ? parse_url($c['url']) : [];
        $url = is_array($url) ? $url : [];

        return ($url['host'] ?? (string) ($c['host'] ?? '')).':'.($url['port'] ?? (string) ($c['port'] ?? ''));
    }

    /** @return array{total_bytes: int, free_bytes: int} */
    private function disk(): array
    {
        $path = storage_path();

        return ['total_bytes' => (int) disk_total_space($path), 'free_bytes' => (int) disk_free_space($path)];
    }

    /**
     * Throws when Centrifugo doesn't answer within 2 s.
     *
     * @return array{nodes: int, clients: int}|null null when real time isn't configured
     */
    public function centrifugo(): ?array
    {
        $url = (string) config('services.centrifugo.url');
        if ($url === '') {
            return null;
        }
        // The body must be a JSON object: an empty PHP array goes out as `[]`, which Centrifugo rejects (the status
        // page showed real time as an outage while it worked).
        $nodes = (array) Http::timeout(2)->withHeaders(['X-API-Key' => (string) config('services.centrifugo.api_key')])
            ->withBody('{}', 'application/json')->post(CentrifugoRealtime::endpoint($url, 'info'))->throw()->json('result.nodes', []);

        return ['nodes' => count($nodes), 'clients' => array_sum(array_map(fn ($n): int => (int) (is_array($n) ? ($n['num_clients'] ?? 0) : 0), $nodes))];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private function safely(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * phpredis answers INFO flat, predis by section.
     *
     * @param  array<mixed>  $info
     * @return array<string, mixed>
     */
    private function flatten(array $info): array
    {
        $flat = [];
        foreach ($info as $k => $v) {
            if (is_array($v)) {
                $flat = [...$flat, ...$this->flatten($v)];
            } else {
                $flat[(string) $k] = $v;
            }
        }

        return $flat;
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
