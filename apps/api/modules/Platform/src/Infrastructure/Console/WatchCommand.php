<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\FailedJobsWatch;

/**
 * Operational alerts (FailedJobsWatch): every minute from the scheduler, in the background, on one server. Sends its
 * alerts itself, synchronously: never through the queue it watches. An exception fails the run (the scheduler records
 * it, and the dead man's switch misses its ping).
 */
final class WatchCommand extends Command
{
    protected $signature = 'platform:watch';

    protected $description = 'Check the failed-jobs signals and alert Trik staff';

    public function handle(FailedJobsWatch $watch): int
    {
        $run = $watch->run();
        $r = $run['reading'];
        $this->line(sprintf('platform:watch failed_jobs rate=%s (%d in %d min) total=%s (~%s rows, %d bytes)',
            $run['rate']->value, $r->lastFiveMinutes, FailedJobsWatch::WINDOW_MINUTES, $run['total']->value,
            $r->totalEstimate ?? 'unknown', $r->totalBytes));

        return self::SUCCESS;
    }
}
