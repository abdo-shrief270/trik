<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

final readonly class ChargeResult
{
    public function __construct(
        public bool $paid,
        public ?string $reference,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
    ) {}
}
