<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use RuntimeException;

/** A product's picture that can't be shown; `reason` is kept with the product for support, and holds no address. */
final class UnreadablePicture extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The picture can\'t be used: '.$reason.'.');
    }
}
