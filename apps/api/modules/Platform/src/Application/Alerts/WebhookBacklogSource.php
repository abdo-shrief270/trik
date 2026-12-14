<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Modules\Platform\Domain\AlertLevel;
use stdClass;

/**
 * `webhooks.backlog`: stored WhatsApp and store deliveries not processed yet, on every shard (admin_webhook_pending,
 * which counts up to the alert line and reads the oldest from the pending-only indexes). Parked deliveries (gave up
 * after 5 attempts) are left out: they never drain by themselves, and HQ lists them.
 *
 * The oldest waiting 600 s, or 5,000 waiting → alert; it closes once under both 300 s and 2,500. Half of each → warn.
 */
final class WebhookBacklogSource extends OpsSource
{
    public const string KEY = 'webhooks.backlog';

    public function __construct(private readonly ShardRouter $shards) {}

    public function family(): string
    {
        return self::KEY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return [self::KEY];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $cap = max(1, (int) self::number('webhooks.alert_pending', 5000));
        $databases = 0;
        $rows = $this->shards->all(function (Connection $db) use ($cap, &$databases): array {
            $databases++;

            return self::bounded($db, fn (): array => $db->select('select * from admin_webhook_pending(?)', [$cap]));
        });

        $now = now();
        $by = [];
        foreach ($rows as $r) {
            /** @var stdClass $r */
            $source = (string) $r->source;
            $by[$source] ??= ['source' => $source, 'pending' => 0, 'oldest_seconds' => null, 'capped' => false];
            $by[$source]['pending'] += (int) $r->pending;
            $by[$source]['capped'] = $by[$source]['capped'] || (int) $r->pending >= $cap;
            if ($r->oldest_at !== null) {
                $age = max(0, (int) Carbon::parse((string) $r->oldest_at)->diffInSeconds($now));
                $by[$source]['oldest_seconds'] = max($by[$source]['oldest_seconds'] ?? 0, $age);
            }
        }
        $ages = array_filter(array_column($by, 'oldest_seconds'), fn (mixed $a): bool => $a !== null);

        return [self::KEY => [
            'pending' => array_sum(array_column($by, 'pending')),
            'capped' => in_array(true, array_column($by, 'capped'), true),
            'oldest_seconds' => $ages !== [] ? max($ages) : null,
            'by_source' => array_values($by),
            'shards' => $databases,
        ]];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        return AlertLevel::loudest(
            AlertLevel::forValue($current, (int) ($reading['oldest_seconds'] ?? 0),
                self::number('webhooks.warn_seconds', 300), self::number('webhooks.alert_seconds', 600), self::number('webhooks.recover_seconds', 300)),
            AlertLevel::forValue($current, (int) ($reading['pending'] ?? 0),
                self::number('webhooks.warn_pending', 2500), self::number('webhooks.alert_pending', 5000), self::number('webhooks.recover_pending', 2500)),
        );
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return [
            'pending' => (int) ($reading['pending'] ?? 0),
            'capped' => (bool) ($reading['capped'] ?? false),
            'oldest_seconds' => isset($reading['oldest_seconds']) ? (int) $reading['oldest_seconds'] : null,
            'by_source' => array_values(array_map(fn (array $s): array => [
                'source' => (string) ($s['source'] ?? ''), 'pending' => (int) ($s['pending'] ?? 0),
                'oldest_seconds' => isset($s['oldest_seconds']) ? (int) $s['oldest_seconds'] : null,
            ], array_filter((array) ($reading['by_source'] ?? []), 'is_array'))),
            'shards' => (int) ($reading['shards'] ?? 0),
        ];
    }
}
