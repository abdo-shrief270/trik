<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Infrastructure\Models\OrderItem;

/** Writes an order's lines (intake and edits alike): the old ones go, the new ones keep their order. */
final class OrderItems
{
    /** @param list<OrderItemInput> $items */
    public static function replace(string $orderId, array $items): void
    {
        OrderItem::query()->where('order_id', $orderId)->delete();
        foreach ($items as $i => $item) {
            OrderItem::query()->create([
                'order_id' => $orderId,
                'external_id' => $item->externalId,
                'sku' => $item->sku,
                'title' => $item->title,
                'variant' => $item->variant,
                'quantity' => $item->quantity,
                'unit_price' => $item->unitPrice,
                'total' => $item->total(),
                'position' => $i,
            ]);
        }
    }
}
