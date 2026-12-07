<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Modules\WhatsApp\Application\LabNumbers;

/**
 * Trik at a glance (#419): from the metadata-only `admin_overview` function (lab workspaces excluded), plus the real
 * webhook backlog and failed jobs. Cached for 5 minutes: the overview is for trends, not live counters.
 */
final class Overview
{
    public const int TTL = 300;

    /** @return array<string, mixed> */
    public function get(int $days = 14): array
    {
        $days = max(1, min(90, $days));

        return Cache::remember("platform:overview:{$days}", self::TTL, function () use ($days): array {
            $data = self::merged($days);

            return [
                ...$data,
                'webhook_backlog' => LabNumbers::realBacklog(),
                'failed_jobs_24h' => Catalog::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * admin_overview() from every database (ADR 0015): sign-ups and the workspace count from the catalog's (shards
     * hold copies of some workspaces only), the activity summed over the shards. One database: one call.
     *
     * @return array<string, mixed>
     */
    private static function merged(int $days): array
    {
        $read = fn (Connection $db): array => (array) json_decode((string) $db->selectOne('select admin_overview(?) as o', [$days])->o, true);
        $catalog = Catalog::connection();
        $data = $read($catalog);
        $others = app(ShardRouter::class)->all(fn (Connection $db): array => $db->getName() === $catalog->getName() ? [] : [$read($db)]);

        foreach ($others as $shard) {
            foreach (['active_7d', 'active_30d', 'numbers_active', 'stores_active'] as $key) {
                $data[$key] = (int) ($data[$key] ?? 0) + (int) ($shard[$key] ?? 0);
            }
            foreach ((array) ($shard['messages_24h'] ?? []) as $key => $n) {
                $data['messages_24h'][$key] = (int) ($data['messages_24h'][$key] ?? 0) + (int) $n;
            }
            $data['orders'] = self::byKey((array) ($data['orders'] ?? []), (array) ($shard['orders'] ?? []), 'day');
            $data['confirmations'] = self::byKey((array) ($data['confirmations'] ?? []), (array) ($shard['confirmations'] ?? []), 'day');
            $codes = self::byKey((array) ($data['failure_codes_24h'] ?? []), (array) ($shard['failure_codes_24h'] ?? []), 'code');
            usort($codes, fn (array $a, array $b): int => $b['count'] <=> $a['count']);
            $data['failure_codes_24h'] = array_slice($codes, 0, 5);
        }

        return $data;
    }

    /**
     * Two lists of rows keyed by $key, their numbers summed (daily series, failure codes).
     *
     * @param  array<int, mixed>  $a
     * @param  array<int, mixed>  $b
     * @return list<array<string, mixed>>
     */
    private static function byKey(array $a, array $b, string $key): array
    {
        $out = [];
        foreach ([...$a, ...$b] as $row) {
            $row = (array) $row;
            $k = (string) ($row[$key] ?? '');
            if (! isset($out[$k])) {
                $out[$k] = $row;

                continue;
            }
            foreach ($row as $field => $value) {
                if ($field !== $key && is_numeric($value)) {
                    $out[$k][$field] = (int) ($out[$k][$field] ?? 0) + (int) $value;
                }
            }
        }
        ksort($out);

        return array_values($out);
    }
}
