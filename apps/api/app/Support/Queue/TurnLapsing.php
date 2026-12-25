<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * The first in a line kept the others waiting for its whole hold and is about to lose its place (inside its workspace).
 * A listener can stop the job from running late: WhatsApp fails the message, so it never leaves after a later one.
 */
final readonly class TurnLapsing
{
    public function __construct(public string $lane, public string $place) {}
}
