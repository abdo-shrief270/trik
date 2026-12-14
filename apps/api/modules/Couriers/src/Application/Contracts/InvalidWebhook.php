<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use RuntimeException;

/** A tracking webhook whose signature or shape doesn't hold: answered 401 / 422, never processed. */
final class InvalidWebhook extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unauthorized = false)
    {
        parent::__construct($message);
    }
}
