<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\InteractsWithQueue;

/** The other half of InOrder: the middleware that lets a job run only when it is first in its line. */
trait WaitsItsTurn
{
    use InteractsWithQueue; // TakeTurn needs the queue's job

    /** Set by a job that queued a fresh copy of itself (the same `exact` place): the copy keeps the place. */
    public bool $keepsTurn = false;

    /** Set by a job that will try again much later and must not make the customer's next messages wait for it. */
    public bool $yieldsTurn = false;

    /** @return list<object> */
    public function middleware(): array
    {
        return [new TakeTurn];
    }
}
