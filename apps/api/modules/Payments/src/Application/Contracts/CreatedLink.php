<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/** The gateway's reference for a payment page and the URL the customer opens. */
final readonly class CreatedLink
{
    public function __construct(public string $reference, public string $url) {}
}
