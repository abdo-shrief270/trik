<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Privacy\PersonalDataMask;
use Illuminate\Support\Collection;
use Modules\Addresses\Application\AddressReasons;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderChangeRequest;
use Modules\Orders\Infrastructure\Models\OrderItem;

/** The API shape of orders (also the order card in chat). Items and open change requests are loaded in one query each. */
final class OrderPresenter
{
    public function __construct(private readonly OrderChangeRequests $changes) {}

    /**
     * @param  list<Order>  $orders
     * @return list<array<string, mixed>>
     */
    public function many(array $orders): array
    {
        $ids = array_map(fn (Order $o): string => $o->id, $orders);
        $reveal = PersonalDataMask::reveals(); // #85: once per list
        $items = OrderItem::query()
            ->whereIn('order_id', $ids)
            ->orderBy('position')
            ->get()
            ->groupBy('order_id');
        $open = $this->changes->openFor($ids);

        return array_map(fn (Order $o): array => $this->one($o, $items->get($o->id) ?? collect(), $open[$o->id] ?? null, $reveal), $orders);
    }

    /**
     * @param  Collection<int, OrderItem>|null  $items
     * @param  OrderChangeRequest|false|null  $change  the open change request (null: none; false: not loaded yet)
     * @param  bool|null  $reveal  show the customer's phone in clear (#85; null: ask the request)
     * @return array<string, mixed>
     */
    public function one(Order $o, ?Collection $items = null, OrderChangeRequest|false|null $change = false, ?bool $reveal = null): array
    {
        $items ??= $o->items()->get();
        if ($change === false) {
            $change = $this->changes->openFor([$o->id])[$o->id] ?? null;
        }
        $money = fn (int $amount): array => ['amount' => $amount, 'currency' => $o->currency];
        $address = $o->deliveryAddress();

        return [
            'id' => $o->id,
            'number' => $o->number,
            'source' => $o->source->value,
            'status' => $o->status->value,
            'stage' => BoardStage::of($o->status, $o->needs_call_at !== null)->value,
            'owner_id' => $o->owner_id,
            'branch_id' => $o->branch_id,
            'risk_score' => $o->risk_score,
            'needs_call' => $o->needs_call_at === null ? null : ['since' => $o->needs_call_at->toIso8601String(), 'reason' => $o->needs_call_reason],
            'hold' => $o->held_at === null ? null : ['since' => $o->held_at->toIso8601String(), 'reason' => (string) $o->hold_reason],
            'deposit' => $o->deposit_status === null ? null : [
                'status' => $o->deposit_status, 'due' => $money((int) $o->deposit_due), 'paid' => $o->deposit_paid === null ? null : $money($o->deposit_paid),
            ],
            'checks' => array_values($o->checks ?? []),
            'risk_action' => $o->risk_action,
            'next_action' => $o->nextAction()?->value,
            'contact_id' => $o->contact_id,
            'customer' => ['name' => $o->customer_name, 'phone' => PersonalDataMask::phone($o->customer_phone, $reveal)],
            'payment_method' => $o->payment_method,
            'subtotal' => $money($o->subtotal),
            'shipping' => $money($o->shipping),
            'discount' => $money($o->discount),
            'total' => $money($o->total),
            'cod_amount' => $money($o->cod_amount),
            'items' => $items->map(fn (OrderItem $i): array => [
                'title' => $i->title,
                'variant' => $i->variant,
                'sku' => $i->sku,
                'quantity' => $i->quantity,
                'unit_price' => $money($i->unit_price),
                'total' => $money($i->total),
            ])->values()->all(),
            'address' => [...$address->toArray(), 'line' => $address->line(), 'needs_fix' => $o->address_needs_fix, 'fixed_at' => $o->address_fixed_at?->toIso8601String(),
                'confidence' => $o->address_confidence, 'check' => self::check($o->address_check)],
            'delivery' => ['courier' => $o->courier, 'tracking_number' => $o->tracking_number, 'tracking_url' => $o->tracking_url,
                'status' => $o->delivery_status?->value, 'status_at' => $o->delivery_status_at?->toIso8601String()],
            'conversation_id' => $o->conversation_id,
            'items_edited_at' => $o->items_edited_at?->toIso8601String(),
            'change_request' => $change?->toApi(),
            'note' => $o->note,
            'placed_at' => $o->placed_at->toIso8601String(),
            'confirmed_at' => $o->confirmed_at?->toIso8601String(),
            'cancelled_at' => $o->cancelled_at?->toIso8601String(),
            'shipped_at' => $o->shipped_at?->toIso8601String(),
            'delivered_at' => $o->delivered_at?->toIso8601String(),
        ];
    }

    /**
     * One order by id, in the API shape (other modules' endpoints that answer with the order).
     *
     * @return array<string, mixed>|null
     */
    public function byId(string $orderId): ?array
    {
        $order = Order::query()->find($orderId);

        return $order === null ? null : $this->one($order);
    }

    /**
     * What the normaliser read (#109, #110), with the reasons in Arabic and English.
     *
     * @param  array<string, mixed>|null  $check
     * @return array<string, mixed>|null
     */
    private static function check(?array $check): ?array
    {
        if ($check === null) {
            return null;
        }
        /** @var list<array{code: string, points: int}> $reasons */
        $reasons = is_array($check['reasons'] ?? null) ? array_values($check['reasons']) : [];

        return [...$check, 'reasons' => AddressReasons::explain($reasons)];
    }

    /**
     * The order card in chat (#105): a customer's latest orders.
     *
     * @return list<array<string, mixed>>
     */
    public function forContact(string $contactId, int $limit = 20): array
    {
        /** @var list<Order> $orders */
        $orders = array_values(Order::query()->where('contact_id', $contactId)->orderByDesc('placed_at')->limit($limit)->get()->all());

        return $this->many($orders);
    }
}
