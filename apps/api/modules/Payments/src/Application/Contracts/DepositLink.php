<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/** A hosted payment page: the gateway's reference for it and the URL the customer opens. */
final readonly class DepositLink
{
    public function __construct(public string $reference, public string $url) {}
}
