<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/** What a gateway reports for a deposit: paid or not, and what it collected (checked against the deposit). */
final readonly class DepositEvent
{
    public function __construct(
        public string $depositId,
        public bool $paid,
        public ?string $reference = null,
        public ?int $amount = null,
        public ?string $currency = null,
    ) {}
}
