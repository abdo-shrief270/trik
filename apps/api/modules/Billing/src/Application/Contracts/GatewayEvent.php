<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

/** What a verified webhook says about one of our payments. */
final readonly class GatewayEvent
{
    public function __construct(
        public string $paymentId,
        public bool $paid,
        public ?string $reference,
        public ?SavedMethod $savedMethod = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        // what the gateway says it collected (piastres) and in what currency: a real gateway must report both, and a
        // paid event that doesn't match the payment is not taken as paid (Payments::settle)
        public ?int $amount = null,
        public ?string $currency = null,
    ) {}
}
