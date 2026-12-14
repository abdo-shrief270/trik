<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

final readonly class CheckoutRequest
{
    public function __construct(
        public string $paymentId,
        public int $amount,
        public string $currency,
        public string $description,
        public ?string $email,
        public string $returnUrl,
    ) {}
}
