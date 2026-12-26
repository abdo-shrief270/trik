<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Modules\Addresses\Application\Places;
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

    /** The order as it is now, locked until the caller's transaction ends: what decides on it (ConfirmOrder) waits its turn. */
    public function findForUpdate(string $orderId): ?OrderSnapshot
    {
        return self::snapshot(Order::query()->lockForUpdate()->find($orderId));
    }

    /**
     * Several orders at once (the call queue), in one query; missing ids are left out.
     *
     * @param  list<string>  $orderIds
     * @return array<string, OrderSnapshot>
     */
    public function many(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $out = [];
        foreach (Order::query()->whereIn('id', array_values(array_unique($orderIds)))->get() as $o) {
            $out[$o->id] = self::of($o);
        }

        return $out;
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
     * The customer's recent orders, newest first (the AI agent answers only about the customer's own orders, WP22).
     *
     * @return list<OrderSnapshot>
     */
    public function recentForContact(string $contactId, int $limit = 5): array
    {
        return array_values(Order::query()->where('contact_id', $contactId)->orderByDesc('placed_at')->orderByDesc('id')
            ->limit(max(1, min($limit, 20)))->get()->map(fn (Order $o): OrderSnapshot => self::snapshotOf($o))->all());
    }

    /**
     * The order's lines, for a summary to the customer.
     *
     * @return list<array{title: string, variant: string|null, quantity: int, sku: string|null}>
     */
    public function items(string $orderId): array
    {
        return array_values(OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()
            ->map(fn (OrderItem $i): array => ['title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity, 'sku' => $i->sku])->all());
    }

    /**
     * The order's lines with their prices and the store's own ids.
     *
     * @return list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}>
     */
    public function lines(string $orderId): array
    {
        return OrderItems::lines($orderId);
    }

    /** Items changed in Trik that the order's store doesn't have yet (#111, #116), or null. */
    public function itemsEdit(string $orderId): ?ItemsEdit
    {
        /** @var Order|null $o */
        $o = Order::query()->find($orderId);
        if ($o === null || ! $o->itemsAwaitStore() || $o->status === OrderStatus::Cancelled) {
            return null; // the store has them, or nobody needs them
        }
        $lines = OrderItems::lines($o->id);

        return new ItemsEdit($lines, $o->items_base['lines'] ?? null, $o->shipping, $o->items_base['shipping'] ?? null,
            $o->total + (int) $o->paid_discount, $o->currency, self::itemsVersion($o, $lines));
    }

    /** @param list<array<string, mixed>> $lines */
    public static function itemsVersion(Order $o, array $lines): string
    {
        return hash('sha256', (string) json_encode([$lines, $o->shipping, $o->discount]));
    }

    /**
     * The lines with these SKUs of the orders from the same source that came after this one, until a moment, and still wait
     * for their customer's yes (#199: who gets the pieces that are left).
     *
     * @param  list<string>  $skus  in lower case
     * @return list<array{order: string, title: string, variant: string|null, quantity: int, sku: string|null}> `order`: its external id
     */
    public function waitingAfter(OrderSnapshot $order, array $skus, DateTimeInterface $until): array
    {
        if ($order->placedAt === null || $skus === []) {
            return [];
        }
        $later = Order::query()->where('source', $order->source)->whereIn('status', [OrderStatus::New, OrderStatus::Confirming, OrderStatus::AwaitingDeposit])
            ->where('placed_at', '<=', $until)
            ->where(fn ($q) => $q->where('placed_at', '>', $order->placedAt)->orWhere(fn ($same) => $same->where('placed_at', $order->placedAt)->where('id', '>', $order->id)))
            ->orderByDesc('placed_at')->limit(1000)->pluck('external_id', 'id');

        return $later->isEmpty() ? [] : array_values(OrderItem::query()->whereIn('order_id', $later->keys()->all())
            ->whereRaw('lower(sku) in ('.implode(', ', array_fill(0, count($skus), '?')).')', $skus)->get()
            ->map(fn (OrderItem $i): array => ['order' => (string) $later[$i->order_id], 'title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity, 'sku' => $i->sku])->all());
    }

    /**
     * What a receipt shows (#217) and what a re-order repeats (#218): the order's money and its lines with prices and the
     * catalogue reference a chat checkout stored (`external_id`). Null when the workspace has no such order.
     *
     * @return array{id: string, contact_id: string, number: string, status: string, currency: string, payment_method: string, subtotal: int, shipping: int, discount: int, total: int, cod_amount: int, customer_name: string|null, address_line: string|null, placed_at: string, conversation_id: string|null, items: list<array{title: string, variant: string|null, quantity: int, sku: string|null, unit_price: int, total: int, external_id: string|null}>}|null
     */
    public function receipt(string $orderId): ?array
    {
        /** @var Order|null $o */
        $o = Order::query()->whereKey($orderId)->first();
        if ($o === null) {
            return null;
        }
        $items = OrderItem::query()->where('order_id', $o->id)->orderBy('position')->get()->map(fn (OrderItem $i): array => [
            'title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity, 'sku' => $i->sku,
            'unit_price' => (int) $i->unit_price, 'total' => (int) $i->total, 'external_id' => $i->external_id,
        ])->all();

        return [
            'id' => $o->id, 'contact_id' => $o->contact_id, 'number' => $o->number, 'status' => $o->status->value, 'currency' => $o->currency,
            'payment_method' => $o->payment_method, 'subtotal' => (int) $o->subtotal, 'shipping' => (int) $o->shipping,
            'discount' => (int) $o->discount, 'total' => (int) $o->total, 'cod_amount' => (int) $o->cod_amount,
            'customer_name' => $o->customer_name, 'address_line' => $o->deliveryAddress()->line(),
            'placed_at' => $o->placed_at->toIso8601String(), 'conversation_id' => $o->conversation_id,
            'items' => array_values($items),
        ];
    }

    /**
     * The ids of the customer's latest orders, newest first (re-order, #218).
     *
     * @return list<string> order ids
     */
    public function recentIdsForContact(string $contactId, int $limit = 5): array
    {
        return array_values(Order::query()->where('contact_id', $contactId)->orderByDesc('placed_at')->orderByDesc('id')->limit(max(1, min($limit, 20)))
            ->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /** The snapshot of a model this module already holds (the public API's presenters). */
    public static function snapshotOf(Order $o): OrderSnapshot
    {
        return self::of($o);
    }

    private static function snapshot(?Order $o): ?OrderSnapshot
    {
        return $o === null ? null : self::of($o);
    }

    private static function of(Order $o): OrderSnapshot
    {
        return new OrderSnapshot(
            $o->id, $o->contact_id, $o->number, $o->status, $o->payment_method, $o->customer_phone,
            $o->customer_name, $o->total, $o->currency, $o->address_needs_fix, $o->placed_at,
            $o->source->value, $o->external_id, $o->deliveryAddress()->toArray(), $o->address_fixed_at !== null,
            $o->address_confidence, $o->nextAction()?->value,
            $o->courier, $o->tracking_number, $o->tracking_url, $o->delivery_status,
            $o->risk_score, $o->held_at !== null, $o->deposit_status, $o->cod_amount, array_values($o->checks ?? []), $o->risk_action,
            $o->owner_id, $o->deliveryAddress()->regionCode(), $o->delivered_at, $o->needs_call_at === null ? null : $o->needs_call_reason,
            amountPaid: $o->paidSoFar(), paidDiscount: (int) $o->paid_discount,
            itemsEdited: $o->items_edited_at !== null, stockAccepted: $o->stock_accepted_at !== null,
        );
    }

    /**
     * Customers whose newest order was placed in [$from, $to) (Automations' "no order for N days", WP21): one grouped
     * query on `orders_orders_contact_idx`, at most `$limit` contacts in id order, after `$after` (the previous page's
     * last).
     *
     * @return list<string> contact ids
     */
    public function contactsLastOrderedBetween(DateTimeInterface $from, DateTimeInterface $to, int $limit = 500, ?string $after = null): array
    {
        return array_values(Order::query()->select('contact_id')->when($after !== null, fn ($q) => $q->where('contact_id', '>', $after))->groupBy('contact_id')
            ->havingRaw('max(placed_at) >= ? and max(placed_at) < ?', [$from, $to])
            ->orderBy('contact_id')->limit(max(1, min($limit, 10000)))
            ->pluck('contact_id')->map(fn (mixed $id): string => (string) $id)->all());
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

    /**
     * Current statuses of these orders (the Google Sheets sync compares them with what it wrote).
     *
     * @param  list<string>  $orderIds
     * @return array<string, OrderStatus> by order id; unknown ids are left out
     */
    public function statuses(array $orderIds): array
    {
        $out = [];
        foreach (array_chunk($orderIds, 1000) as $chunk) {
            foreach (Order::query()->whereIn('id', $chunk)->get(['id', 'status']) as $o) {
                $out[(string) $o->id] = $o->status;
            }
        }

        return $out;
    }

    /**
     * Orders created after a point, oldest first, flattened for a spreadsheet row (Google Sheets sync, #120).
     *
     * @param  array{created_at: string, id: string}|null  $after  where the previous page ended
     * @return list<array{id: string, created_at: string, number: string, placed_at: string, customer_name: string|null, customer_phone: string, address: string|null, governorate: string|null, items: string, total: int, currency: string, payment_method: string, status: OrderStatus, tracking_number: string|null, amount_paid: int, cod_amount: int}>
     */
    public function createdAfter(?array $after, int $limit): array
    {
        $orders = Order::query()
            ->when($after !== null, fn ($q) => $q->whereRaw('(created_at, id) > (?::timestamptz, ?::uuid)', [$after['created_at'] ?? '', $after['id'] ?? '']))
            ->orderBy('created_at')->orderBy('id')->limit(max(1, min($limit, 500)))->get();
        if ($orders->isEmpty()) {
            return [];
        }

        return self::sheetRows($orders);
    }

    /**
     * Those of these orders whose items, address or payment changed in Trik, as the sheet's rows: what a seller who works
     * from the sheet has to know (#120).
     *
     * @param  list<string>  $orderIds
     * @return array<string, array{id: string, created_at: string, number: string, placed_at: string, customer_name: string|null, customer_phone: string, address: string|null, governorate: string|null, items: string, total: int, currency: string, payment_method: string, status: OrderStatus, tracking_number: string|null, amount_paid: int, cod_amount: int}> by order id
     */
    public function changedInTrik(array $orderIds): array
    {
        $out = [];
        foreach (array_chunk($orderIds, 1000) as $chunk) {
            $orders = Order::query()->whereIn('id', $chunk)
                ->where(fn ($q) => $q->whereNotNull('items_edited_at')->orWhereNotNull('address_fixed_at')->orWhereNotNull('amount_paid'))->get();
            foreach (self::sheetRows($orders) as $row) {
                $out[$row['id']] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return list<array{id: string, created_at: string, number: string, placed_at: string, customer_name: string|null, customer_phone: string, address: string|null, governorate: string|null, items: string, total: int, currency: string, payment_method: string, status: OrderStatus, tracking_number: string|null, amount_paid: int, cod_amount: int}>
     */
    private static function sheetRows(Collection $orders): array
    {
        $items = [];
        foreach (OrderItem::query()->whereIn('order_id', $orders->pluck('id'))->orderBy('position')->get() as $i) {
            $items[(string) $i->order_id][] = $i->quantity.' × '.$i->title.($i->variant === null ? '' : ' ('.$i->variant.')');
        }

        return array_values($orders->map(function (Order $o) use ($items): array {
            $address = $o->deliveryAddress();

            return [
                'id' => $o->id, 'created_at' => (string) $o->created_at?->format('Y-m-d H:i:s.uP'), 'number' => $o->number,
                'placed_at' => $o->placed_at->toIso8601String(), 'customer_name' => $o->customer_name, 'customer_phone' => $o->customer_phone,
                'address' => $address->line(), 'governorate' => $address->governorate?->nameAr() ?? Places::nameOf($address->region),
                'items' => implode('، ', $items[$o->id] ?? []), 'total' => $o->total, 'currency' => $o->currency,
                'payment_method' => $o->payment_method, 'status' => $o->status, 'tracking_number' => $o->tracking_number,
                'amount_paid' => $o->paidSoFar(), 'cod_amount' => $o->cod_amount,
            ];
        })->all());
    }
}
