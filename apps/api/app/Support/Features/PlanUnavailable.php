<?php

declare(strict_types=1);

namespace App\Support\Features;

use RuntimeException;
use Throwable;

/**
 * The workspace's plan couldn't be read (its shard is away). Carries the rest of the feature state, read from the
 * catalog, without a plan: features sold by plan are off until the plan can be read again; everything else is as usual.
 *
 * @phpstan-import-type State from Features
 */
final class PlanUnavailable extends RuntimeException
{
    /** @param  State  $state */
    public function __construct(public readonly array $state, Throwable $previous)
    {
        parent::__construct("The workspace's plan can't be read; features sold by plan are off until it can.", 0, $previous);
    }
}
