<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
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
        return [
            'at' => now()->toIso8601String(),
            'queues' => $this->queues(),
            'scheduler' => $this->scheduler(),
            'webhooks' => $this->webhooks(),
            'postgres' => $this->safely(fn (): array => $this->postgres()),
            'redis' => $this->safely(fn (): array => $this->redis()),
            'disk' => $this->safely(fn (): array => $this->disk()),
            'centrifugo' => $this->safely(fn (): ?array => $this->centrifugo()),
            // the watch's last stored reading (platform:watch); never measured here
            'failed_jobs_watch' => $this->safely(fn (): ?array => app(PlatformAlerts::class)->failedJobsSnapshot()),
        ];
    }

    /** @return list<string> the queues the workers serve */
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

        return array_map(function (string $name) use ($failed): array {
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
        }, self::queueNames());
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

    /** @return array<string, mixed> */
    private function redis(): array
    {
        $info = $this->flatten((array) Redis::connection()->command('info'));

        return [
            'used_bytes' => (int) ($info['used_memory'] ?? 0),
            'peak_bytes' => (int) ($info['used_memory_peak'] ?? 0),
            'max_bytes' => (int) ($info['maxmemory'] ?? 0),
            'clients' => (int) ($info['connected_clients'] ?? 0),
            'version' => isset($info['redis_version']) ? (string) $info['redis_version'] : null,
        ];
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
