<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use DateTimeImmutable;

/** A store's customer record. The phone is in international digits (PhoneNumber) or null. */
final readonly class CustomerInput
{
    public function __construct(
        public string $externalId,
        public DateTimeImmutable $updatedAt,
        public ?string $phone = null,
        public ?string $name = null,
        public ?string $email = null,
        public ?int $ordersCount = null,
        public ?int $totalSpent = null,
        public ?bool $acceptsMarketing = null,
    ) {}
}
