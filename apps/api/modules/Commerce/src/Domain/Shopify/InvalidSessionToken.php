<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain\Shopify;

use RuntimeException;

/** A Shopify session token that doesn't check out; $reason is one of InstallFailed's codes. */
final class InvalidSessionToken extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Shopify session token refused: {$reason}");
    }
}
