<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;

/** Read access to orders for other modules (active workspace only). */
final class OrderReader
{
    public function find(string $orderId): ?OrderSnapshot
    {
        return self::snapshot(Order::query()->find($orderId));
    }

    /** An order from a store, by the store's own id (e.g. Shopify's order id). */
    public function findByExternal(string $source, string $externalId): ?OrderSnapshot
    {
        return self::snapshot(Order::query()->where('source', $source)->where('external_id', $externalId)->first());
    }

    /** The customer's most recent order (quick-reply variables, #64). */
    public function latestForContact(string $contactId): ?OrderSnapshot
    {
        return self::snapshot(Order::query()->where('contact_id', $contactId)->orderByDesc('placed_at')->orderByDesc('id')->first());
    }

    /**
     * The order's lines, for a summary to the customer.
     *
     * @return list<array{title: string, variant: string|null, quantity: int}>
     */
    public function items(string $orderId): array
    {
        return array_values(OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()
            ->map(fn (OrderItem $i): array => ['title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity])->all());
    }

    private static function snapshot(?Order $o): ?OrderSnapshot
    {
        return $o === null ? null : new OrderSnapshot(
            $o->id, $o->contact_id, $o->number, $o->status, $o->payment_method, $o->customer_phone,
            $o->customer_name, $o->total, $o->currency, $o->address_needs_fix, $o->placed_at,
            $o->source->value, $o->external_id, $o->deliveryAddress()->toArray(), $o->address_fixed_at !== null,
            $o->address_confidence, $o->nextAction()?->value,
            $o->courier, $o->tracking_number, $o->tracking_url, $o->delivery_status,
        );
    }

    /**
     * The workspace's most recent orders that aren't finished (delivered, refused or cancelled).
     *
     * @return list<string>
     */
    public function openOrderIds(int $limit): array
    {
        return array_values(Order::query()
            ->whereNotIn('status', [OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Cancelled])
            ->orderByDesc('placed_at')->limit($limit)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }
}
