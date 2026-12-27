<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use App\Support\Queue\LongQueue;
use App\Support\Sharding\Catalog;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;
use Modules\Platform\Application\SystemHealth;
use Modules\Platform\Domain\AlertLevel;

/**
 * `queue.lag.<queue>`: how long the oldest job waiting on each queue the workers serve has waited (Redis: LINDEX 0
 * and LLEN per queue, nothing else). 300 s → alert, closes under 120 s; 150 s → warn. `long` (LongQueue), where a job may wait for an
 * import of an hour: 3 hours, 2 hours.
 *
 * A job's wait starts when it became available, not when it was created: a delayed job (a reminder due in an hour)
 * reaches the list an hour after `createdAt`, so its `delay` is added. A job released for a retry carries no time of
 * its own: its wait counts from the first run that found it at the head (the stored reading's `head_since`), so it
 * alerts only if it stays there. Only with the Redis queue; another driver has no keys.
 */
final class QueueLagSource extends OpsSource
{
    public const string FAMILY = 'queue.lag';

    public function family(): string
    {
        return self::FAMILY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        if (! Queue::connection() instanceof RedisQueue) {
            return [];
        }

        return array_map(fn (string $q): string => self::FAMILY.".{$q}", self::queues());
    }

    /** @return list<string> also `long`, which nobody would miss for hours if no worker read it */
    private static function queues(): array
    {
        return array_values(array_unique([...SystemHealth::queueNames(), LongQueue::name()]));
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $queue = Queue::connection();
        if (! $queue instanceof RedisQueue) {
            return [];
        }
        $keys = $this->keys();
        $previous = Catalog::table('platform_alerts')->whereIn('key', $keys)->pluck('last_reading', 'key');
        $redis = $queue->getConnection();
        $now = now()->getTimestamp();

        $readings = [];
        foreach (self::queues() as $name) {
            $key = self::FAMILY.".{$name}";
            $list = $queue->getQueue($name);
            $pending = (int) $redis->llen($list);
            $raw = $pending > 0 ? $redis->lindex($list, 0) : null;
            $job = is_string($raw) ? json_decode($raw, true) : null;
            $head = null;
            $since = null;
            if (is_array($job)) {
                $head = is_string($job['uuid'] ?? null) ? $job['uuid'] : null;
                if ((int) ($job['attempts'] ?? 0) === 0 && is_int($job['createdAt'] ?? null)) {
                    $since = $job['createdAt'] + max(0, (int) ($job['delay'] ?? 0));
                } else {
                    $before = json_decode((string) ($previous[$key] ?? ''), true);
                    $since = is_array($before) && $head !== null && ($before['head'] ?? null) === $head && is_int($before['head_since'] ?? null)
                        ? $before['head_since'] : $now;
                }
            }
            $readings[$key] = [
                'queue' => $name, 'pending' => $pending,
                'oldest_seconds' => $since !== null ? max(0, $now - $since) : null,
                'head' => $head, 'head_since' => $since,
            ];
        }

        return $readings;
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        $oldest = (int) ($reading['oldest_seconds'] ?? 0);

        return $key === self::FAMILY.'.'.LongQueue::NAME
            ? AlertLevel::forValue($current, $oldest, self::number('queue_lag.long.warn_seconds', 7200), self::number('queue_lag.long.alert_seconds', 10800), self::number('queue_lag.long.recover_seconds', 7200))
            : AlertLevel::forValue($current, $oldest, self::number('queue_lag.warn_seconds', 150), self::number('queue_lag.alert_seconds', 300), self::number('queue_lag.recover_seconds', 120));
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return [
            'queue' => (string) ($reading['queue'] ?? ''),
            'pending' => (int) ($reading['pending'] ?? 0),
            'oldest_seconds' => isset($reading['oldest_seconds']) ? (int) $reading['oldest_seconds'] : null,
        ];
    }
}
