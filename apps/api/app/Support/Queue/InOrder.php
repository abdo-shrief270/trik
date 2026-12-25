<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * A queued job that must not run before the ones ahead of it in its line (Turns), whatever the number of workers.
 * Use the WaitsItsTurn trait with it.
 */
interface InOrder
{
    /** Read when the job is queued. Null: this one keeps no order. */
    public function turn(): ?Turn;
}
