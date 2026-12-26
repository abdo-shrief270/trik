<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Infrastructure\Models\OrderItem;

/** Writes an order's lines (intake and edits alike): the old ones go, the new ones keep their order. */
final class OrderItems
{
    /** @return list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}> */
    public static function lines(string $orderId): array
    {
        return array_values(OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()->map(fn (OrderItem $i): array => [
            'title' => $i->title, 'variant' => $i->variant, 'sku' => $i->sku, 'quantity' => $i->quantity, 'unit_price' => $i->unit_price, 'external_id' => $i->external_id,
        ])->all());
    }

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
