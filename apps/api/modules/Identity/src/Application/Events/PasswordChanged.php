<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Events;

/** A person changed their own password while signed in (S2). Dispatched inside the change's transaction. */
final readonly class PasswordChanged
{
    public function __construct(public string $userId) {}
}
