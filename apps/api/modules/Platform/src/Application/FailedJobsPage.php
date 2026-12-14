<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\Cursor;
use stdClass;

/**
 * One page of HQ's failed-jobs list (#504). A filtered page can be `partial`: it stopped on its time budget before it
 * filled up or reached the end of the search window, and `next` searches on from `searchedBackTo`.
 */
final readonly class FailedJobsPage
{
    /** @param  list<stdClass>  $items */
    public function __construct(
        public array $items,
        public int $perPage,
        public ?Cursor $next,
        public ?Cursor $previous = null,
        public ?CarbonImmutable $searchedBackTo = null,
        public bool $partial = false,
    ) {}
}
