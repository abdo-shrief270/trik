<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

/** A method the payer chose to save at checkout: the gateway's token and what can be shown of it. */
final readonly class SavedMethod
{
    public function __construct(public string $token, public ?string $brand, public ?string $last4, public ?string $expires) {}
}
