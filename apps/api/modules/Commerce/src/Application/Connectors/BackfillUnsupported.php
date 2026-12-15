<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use RuntimeException;

/** The platform can't list past orders (EasyOrders, custom stores), or the store isn't ready for it. */
final class BackfillUnsupported extends RuntimeException
{
    public function __construct(public readonly string $reason = 'backfill-unsupported', string $message = 'This platform has no way to list past orders; new orders arrive as they are placed.')
    {
        parent::__construct($message);
    }
}
