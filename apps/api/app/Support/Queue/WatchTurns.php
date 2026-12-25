<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The time limit of a line in which jobs wait (Turns): queued when the first one is put aside, it comes back when the
 * job ahead has used up its hold, and passes over one that is stuck or lost with its worker. One per line.
 */
final class WatchTurns implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $lane, public readonly int $hold, public readonly string $token) {}

    public function handle(Turns $turns): void
    {
        $again = $turns->watch((string) ($this->connection ?? config('queue.default')), $this->lane, $this->hold, $this->token);
        if ($again !== null) {
            self::dispatch($this->lane, $this->hold, $this->token)->onConnection($this->connection)->onQueue($this->queue)->delay($again);
        }
    }
}
