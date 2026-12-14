<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

use RuntimeException;

/** The gateway can't be used here: not configured (no merchant account yet), or the fake one in production. */
final class GatewayUnavailable extends RuntimeException {}
