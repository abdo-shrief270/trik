<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Contracts;

use RuntimeException;

/**
 * A platform refused or failed a spend request. `code` is stable and shown to the seller (token-invalid, rate-limited,
 * unavailable, bad-response, not-configured); the message never holds the token or the response body.
 */
final class AdSpendFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false)
    {
        parent::__construct("Ad spend request failed: {$reason}");
    }
}
