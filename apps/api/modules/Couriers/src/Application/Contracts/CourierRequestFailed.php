<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use RuntimeException;

/** The courier refused the request or didn't answer. */
final class CourierRequestFailed extends RuntimeException {}
