<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
            /** @var array<string, mixed> $data */
            $data = json_decode((string) DB::selectOne('select admin_overview(?) as o', [$days])->o, true);

            return [
                ...$data,
                'webhook_backlog' => LabNumbers::realBacklog(),
                'failed_jobs_24h' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }
}
