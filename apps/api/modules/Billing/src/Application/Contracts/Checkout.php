<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

/** A hosted checkout: the gateway's reference for it and the page the payer opens. */
final readonly class Checkout
{
    public function __construct(public string $reference, public string $url) {}
}
