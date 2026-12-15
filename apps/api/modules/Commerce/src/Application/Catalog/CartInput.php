<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use DateTimeImmutable;

/** A cart or checkout; abandoned while not completed. `items`: [{title, quantity, unit_price, sku, product_id}]. */
final readonly class CartInput
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public string $externalId,
        public DateTimeImmutable $updatedAt,
        public ?string $phone = null,
        public ?string $name = null,
        public ?string $email = null,
        public ?string $currency = null,
        public ?int $total = null,
        public array $items = [],
        public ?string $recoveryUrl = null,
        public bool $completed = false,
    ) {}
}
