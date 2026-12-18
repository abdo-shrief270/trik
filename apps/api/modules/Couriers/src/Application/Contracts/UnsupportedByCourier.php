<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use RuntimeException;

/** The courier's connector can't do this (see its capabilities): answered 409 `courier-unsupported`. */
final class UnsupportedByCourier extends RuntimeException
{
    public static function of(string $provider, CourierCapability $capability): self
    {
        return new self("The {$provider} connector does not support {$capability->value}.");
    }
}
