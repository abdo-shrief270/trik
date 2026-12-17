<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

use RuntimeException;

/** The gateway refused the request, or didn't answer (`unreachable`: a timeout or a 5xx). */
final class GatewayRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unreachable = false)
    {
        parent::__construct($message);
    }
}
