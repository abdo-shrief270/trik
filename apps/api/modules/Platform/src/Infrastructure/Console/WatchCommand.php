<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\Alerts\OpsWatch;
use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Domain\AlertLevel;

/**
 * Operational alerts (OpsWatch: failed jobs, queue lag, webhook backlog, late scheduled tasks, backups, Redis memory):
 * every minute from the scheduler, in the background, on one server. Sends its alerts itself, synchronously: never
 * through the queue it watches. A source it can't read is unknown for the run; any other exception fails the run (the
 * scheduler records it, and the dead man's switch misses its ping).
 */
final class WatchCommand extends Command
{
    protected $signature = 'platform:watch';

    protected $description = 'Check the operational signals (failed jobs, queues, webhooks, scheduler, backups, Redis) and alert Trik staff';

    public function handle(OpsWatch $watch): int
    {
        $run = $watch->run();
        $levels = $run['levels'];
        $r = $run['readings'][PlatformAlerts::RATE] ?? null;
        if ($r !== null) {
            $this->line(sprintf('platform:watch failed_jobs rate=%s (%d in %d min) total=%s (~%d rows, %d bytes)',
                $levels[PlatformAlerts::RATE]->value ?? 'unknown', (int) ($r['failed_last_5m'] ?? 0), FailedJobsWatch::WINDOW_MINUTES,
                ($levels[PlatformAlerts::TOTAL] ?? null)->value ?? 'unknown', (int) ($r['total_estimate'] ?? 0), (int) ($r['total_bytes'] ?? 0)));
        }
        // the rest (and failed jobs too when they couldn't be read)
        $others = $r === null ? $levels : array_filter($levels, fn (string $key): bool => ! str_starts_with($key, FailedJobsWatch::FAMILY.'.'), ARRAY_FILTER_USE_KEY);
        if ($others !== []) {
            $this->line('platform:watch '.implode(' ', array_map(fn (string $k, ?AlertLevel $l): string => "{$k}=".($l->value ?? 'unknown'),
                array_keys($others), $others)));
        }

        return self::SUCCESS;
    }
}
