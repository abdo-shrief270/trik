<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Domain\OrderLines;

/**
 * Items changed in Trik that the store doesn't have yet (#111, #116): what was agreed, and what the store had when they
 * were changed.
 *
 * @phpstan-import-type Line from OrderLines
 */
final readonly class ItemsEdit
{
    public function __construct(
        /** @var list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}> */
        public array $lines,
        /** @var list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}>|null the store's lines then; null when nobody kept them (changed before Trik wrote items back) */
        public ?array $baseLines,
        public int $shipping,
        public ?int $baseShipping,
        /** what the store's order must come to: the agreed total, before the discount given for paying online */
        public int $storeTotal,
        public string $currency,
        /** changes with every edit: ManageOrder::itemsSynced() takes it back */
        public string $version,
    ) {}
}
