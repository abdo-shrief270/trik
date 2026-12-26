<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use DateTimeImmutable;

/** A product as a store sends it, money in minor units. `variants`: [{external_id, title, sku, price, stock}]. */
final readonly class ProductInput
{
    /** @param list<array{external_id: string, title: string, sku: string|null, price: int|null, stock: int|null, tracked?: bool|null}> $variants `tracked`: whether the store counts it, when it says (Shopify) */
    public function __construct(
        public string $externalId,
        public string $title,
        public DateTimeImmutable $updatedAt,
        public string $status = 'active',
        public ?string $sku = null,
        public ?int $price = null,
        public ?string $currency = null,
        public ?int $stock = null,
        public ?string $imageUrl = null,
        public ?string $url = null,
        public array $variants = [],
    ) {}
}
