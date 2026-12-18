<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

use RuntimeException;

/** A webhook that isn't the gateway's (`unauthorized`: 401) or can't be read (422). */
final class InvalidGatewayWebhook extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unauthorized = false)
    {
        parent::__construct($message);
    }
}
