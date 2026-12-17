<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

use RuntimeException;

/** The gateway can't do this (e.g. refunds): 409 `gateway-unsupported`. */
final class UnsupportedByGateway extends RuntimeException {}
