<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Events;

/** A person confirmed their new email (S1) with the link sent to it. Dispatched inside the change's transaction. */
final readonly class EmailChanged
{
    public function __construct(public string $userId) {}
}
