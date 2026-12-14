<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

use RuntimeException;

/** A webhook whose signature or body doesn't check out. */
final class InvalidWebhook extends RuntimeException {}
