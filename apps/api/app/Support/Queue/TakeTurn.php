<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Throwable;

/**
 * Runs a job only when it is first in its line. Otherwise its payload is put aside, untouched (no attempt is spent and
 * no worker waits), and the job ahead of it brings it back the moment it is done: see Turns.
 */
final class TakeTurn
{
    public function handle(object $command, Closure $next): mixed
    {
        $turns = app(Turns::class);
        $job = $command->job ?? null;
        $turn = $job instanceof Job ? $turns->of($job) : null;
        if (! $job instanceof Job || $turn === null) {
            return $next($command); // the sync queue, or a job without a line
        }
        if (! $turns->enter($job, $turn)) {
            $job->delete(); // put aside: its payload waits in the line

            return null;
        }

        try {
            $result = $turns->during($job, $turn, fn (): mixed => $next($command));
        } catch (Throwable $e) {
            $turns->pause($job, $turn); // it keeps its place for the next try (or leaves the line: JobFailed)

            throw $e;
        }
        $again = $job->isReleased() && ! ($command->yieldsTurn ?? false);
        if ($again || ($command->keepsTurn ?? false)) {
            $turns->pause($job, $turn);
        } else {
            $turns->leave($job, $turn);
        }

        return $result;
    }
}
