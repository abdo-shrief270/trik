<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Jobs;

use Carbon\CarbonInterval;
use DateInterval;
use DateTimeInterface;

/**
 * A unique job's lock held for its delay plus `$uniqueFor` (review of #593): a backfill delays a day's job by up to its
 * stagger times its workspace limit (6,000 s with the defaults), so a fixed 900 s lock ran out while the job still
 * waited and a second copy could be queued next to it. Laravel's UniqueLock reads this method before the property.
 * The delay is set before the lock is taken (the pending dispatch takes it when it is sent).
 */
trait LockOutlastsDelay
{
    public function uniqueFor(): int
    {
        $delay = $this->delay;
        $seconds = match (true) {
            is_int($delay) => $delay,
            $delay instanceof DateTimeInterface => $delay->getTimestamp() - now()->getTimestamp(),
            $delay instanceof DateInterval => (int) CarbonInterval::instance($delay)->totalSeconds,
            default => 0,
        };

        return $this->uniqueFor + max(0, $seconds);
    }
}
