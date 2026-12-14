<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Illuminate\Support\Facades\Redis;
use Modules\Platform\Domain\AlertLevel;

/**
 * `redis.memory.<role>`: used_memory over maxmemory (INFO memory) of one Redis role (#361/#513).
 * - `queue` (queues, sessions, locks, idempotency; AOF, noeviction): full, it refuses writes and jobs are lost at the
 *   source. 60 % → warn, 80 % → alert, closes under 70 %.
 * - `cache` (may evict): full is how an LRU cache lives, so it only warns, at 95 %.
 * No maxmemory (0) means no line to measure against: unknown, never ok and never alert. When both roles share one
 * server (AlertSources), only `queue` is kept.
 */
final class RedisMemorySource extends OpsSource
{
    public const string FAMILY = 'redis.memory';

    /** @param 'queue'|'cache' $role */
    public function __construct(private readonly string $role, private readonly string $connection) {}

    public function family(): string
    {
        return self::FAMILY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return [self::FAMILY.".{$this->role}"];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $info = self::flatten((array) Redis::connection($this->connection)->command('info', ['memory']));
        $max = (int) ($info['maxmemory'] ?? 0);
        if ($max <= 0) {
            throw new SourceUnreadable('maxmemory is not set');
        }
        $used = (int) ($info['used_memory'] ?? 0);

        return [self::FAMILY.".{$this->role}" => [
            'role' => $this->role, 'used_bytes' => $used, 'max_bytes' => $max, 'ratio' => round($used / $max, 4),
            'policy' => isset($info['maxmemory_policy']) ? (string) $info['maxmemory_policy'] : null,
        ]];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        $ratio = (float) ($reading['ratio'] ?? 0);

        return $this->role === 'queue'
            ? AlertLevel::forValue($current, $ratio, self::number('redis.queue_warn', 0.6), self::number('redis.queue_alert', 0.8), self::number('redis.queue_recover', 0.7))
            : AlertLevel::forValue($current, $ratio, self::number('redis.cache_warn', 0.95), null);
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return [
            'role' => (string) ($reading['role'] ?? $this->role),
            'used_bytes' => (int) ($reading['used_bytes'] ?? 0),
            'max_bytes' => (int) ($reading['max_bytes'] ?? 0),
            'ratio' => (float) ($reading['ratio'] ?? 0),
            'policy' => isset($reading['policy']) ? (string) $reading['policy'] : null,
        ];
    }

    /**
     * phpredis answers INFO flat, predis by section.
     *
     * @param  array<mixed>  $info
     * @return array<string, mixed>
     */
    private static function flatten(array $info): array
    {
        $flat = [];
        foreach ($info as $k => $v) {
            if (is_array($v)) {
                $flat = [...$flat, ...self::flatten($v)];
            } else {
                $flat[(string) $k] = $v;
            }
        }

        return $flat;
    }
}
