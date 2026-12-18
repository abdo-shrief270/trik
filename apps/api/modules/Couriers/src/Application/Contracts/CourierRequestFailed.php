<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use RuntimeException;

/** The courier refused the request, or didn't answer (`unreachable`: a timeout or a 5xx, worth trying again). */
final class CourierRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unreachable = false)
    {
        parent::__construct($message);
    }
}
