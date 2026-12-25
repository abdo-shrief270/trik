<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\SystemHealth;

/**
 * The sources `platform:watch` checks (OpsWatch) and HQ lists (PlatformAlerts::snapshot()), in order. Built per call:
 * the Redis roles follow the configuration (one Redis serving both roles is one `queue` source).
 */
final class AlertSources
{
    /** @param list<AlertSource>|null $sources fixed sources (tests); null: the configured ones */
    public function __construct(private readonly ?array $sources = null) {}

    /** @return list<AlertSource> */
    public function all(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }
        $queue = (string) config('queue.connections.redis.connection', 'default');
        $cache = (string) config('cache.stores.redis.connection', 'cache');
        $sources = [
            app(FailedJobsWatch::class),
            app(QueueLagSource::class),
            app(WebhookBacklogSource::class),
            app(SchedulerSource::class),
            app(BackupsSource::class),
            new RedisMemorySource('queue', $queue),
            app(TombstoneKeySource::class),
            app(GoServicesSource::class),
        ];
        if (SystemHealth::server($cache) !== SystemHealth::server($queue)) {
            $sources[] = new RedisMemorySource('cache', $cache);
        }

        return $sources;
    }
}
