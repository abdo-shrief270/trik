<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Connectors\RedisConnector;

/** Makes the `redis` queue connections RecoveringRedisQueues. */
final class RecoveringRedisConnector extends RedisConnector
{
    /** @param array<string, mixed> $config */
    public function connect(array $config): RecoveringRedisQueue
    {
        return new RecoveringRedisQueue(
            $this->redis, $config['queue'], $config['connection'] ?? $this->connection, $config['retry_after'] ?? 60,
            $config['block_for'] ?? null, $config['after_commit'] ?? false, $config['migration_batch_size'] ?? -1,
        );
    }
}
