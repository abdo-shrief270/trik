<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Events\EventPublisher;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderConfirmed;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;

/**
 * What the team does to an order: confirm, cancel, fix the address, flag it, add a note, change its items (#111); and
 * what couriers report (#113).
 */
final class ManageOrder
{
    public function __construct(private readonly EventPublisher $events, private readonly OrderNotifier $notifier, private readonly AddressScore $score) {}

    /**
     * @param  'whatsapp'|'call'|'sms'|'agent'  $channel
     */
    public function moveTo(Order $order, OrderStatus $to, ?string $actorId, string $channel = 'agent', ?string $reason = null, ?CancelReason $reasonCode = null): Order
    {
        $from = $order->status;

        if ($from === $to) {
            return $order; // idempotent: confirming a confirmed order is a no-op
        }

        if (! $from->canMoveTo($to)) {
            throw Problem::conflict('invalid-transition', "An order that is {$from->value} cannot become {$to->value}.");
        }

        if ($to === OrderStatus::Confirmed && $order->address_needs_fix) {
            throw Problem::conflict('address-needs-fix', 'Fix the delivery address before confirming this order.');
        }

        $delivery = DB::transaction(function () use ($order, $from, $to, $actorId, $channel, $reason, $reasonCode): ?DeliveryStatus {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== $from) {
                throw Problem::conflict('order-changed', 'The order changed meanwhile. Reload it and try again.');
            }

            $order->status = $to;
            if (! $to->isPendingConfirmation()) {
                $order->needs_call_at = null;
                $order->needs_call_reason = null;
            }
            $column = $to->timestampColumn();
            if ($column !== null) {
                $order->{$column} = now();
            }
            $order->save();

            OrderTimeline::add($order->id, 'status_changed', $actorId, array_filter([
                'from' => $from->value, 'to' => $to->value, 'channel' => $channel, 'reason' => $reason,
                // why it was cancelled, for the confirmation report (#142)
                'reason_code' => $to === OrderStatus::Cancelled ? $reasonCode?->value : null,
            ], fn (?string $v): bool => $v !== null));

            // shipped / delivered / returned by a person: the delivery status follows, unless a courier said more
            $delivery = DeliveryStatus::fromOrderStatus($to);
            // the locked row's: a courier may have moved it since $order was read
            if ($delivery === null || ! $delivery->follows($locked->delivery_status)) {
                return null;
            }
            $order->fill(['delivery_status' => $delivery, 'delivery_status_at' => now()])->save();
            OrderTimeline::add($order->id, 'delivery_status', $actorId, ['status' => $delivery->value, 'by' => $channel]);

            return $delivery;
        });

        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, 'status_changed', $from, $to, $actorId));
        if ($to === OrderStatus::Confirmed) {
            $this->events->publish(new OrderConfirmed($order->workspace_id, $order->id, $channel, $actorId));
        }
        if ($delivery !== null) {
            $this->events->publish(new OrderDeliveryChanged($order->workspace_id, $order->id, $delivery, $channel));
        }
        $this->notifier->changed($order);

        return $order;
    }

    /**
     * The same, for other modules that hold only the order id (the confirmation engine).
     *
     * @param  'whatsapp'|'call'|'sms'|'agent'  $channel
     */
    public function moveById(string $orderId, OrderStatus $to, ?string $actorId, string $channel, ?string $reason = null, ?CancelReason $reasonCode = null): void
    {
        $this->moveTo(Order::query()->findOrFail($orderId), $to, $actorId, $channel, $reason, $reasonCode);
    }

    /** Confirmation needs a person (no reply, a change requested…): the order joins "needs a call". */
    public function markNeedsCall(string $orderId, string $reason): void
    {
        $order = Order::query()->findOrFail($orderId);

        if ($order->status->isPendingConfirmation() && $order->needs_call_at === null) {
            $this->save($order, ['needs_call_at' => now(), 'needs_call_reason' => $reason], 'needs_call', null, ['reason' => $reason]);
        }
    }

    /** Back to waiting for the customer (e.g. the team sent another reminder). */
    public function clearNeedsCall(string $orderId): void
    {
        $order = Order::query()->findOrFail($orderId);

        if ($order->needs_call_at !== null) {
            $this->save($order, ['needs_call_at' => null, 'needs_call_reason' => null], 'needs_call_cleared', null);
        }
    }

    /** Who is responsible for the order (null = nobody). The caller checks the person may see orders. */
    public function assignOwner(Order $order, ?string $ownerId, ?string $actorId): Order
    {
        return $this->save($order, ['owner_id' => $ownerId], 'owner_changed', $actorId, ['owner_id' => $ownerId]);
    }

    /** Puts the agent's structured address on the order (#344); the store's original stays in `raw`. */
    public function fixAddress(Order $order, Address $address, ?string $actorId): Order
    {
        $before = $order->deliveryAddress();
        $merged = new Address(
            $address->raw ?? $before->raw,
            $address->governorate, $address->area, $address->street, $address->building, $address->floor, $address->apartment, $address->landmark,
        );

        if (! $merged->isDeliverable()) {
            throw Problem::unprocessable('address-incomplete', 'A delivery address needs at least the governorate, the area and the street.');
        }

        return $this->save($order, [
            'address' => $merged->toArray(),
            'address_needs_fix' => false,
            'address_fixed_at' => now(),
            ...$this->score->columns($merged),
        ], 'address_fixed', $actorId, ['address' => $merged->toArray()]);
    }

    /**
     * The customer wrote their address in chat (#108) and the normaliser is confident in it: it goes on the order as
     * the fixed address (the store's original text stays in `raw`), with its score, and the flag is cleared.
     */
    public function captureAddress(string $orderId, NormalisedAddress $read): Order
    {
        $order = Order::query()->findOrFail($orderId);
        $parsed = $read->address;
        $address = new Address(
            $order->deliveryAddress()->raw ?? $parsed->raw,
            $parsed->governorate, $parsed->area, $parsed->street, $parsed->building, $parsed->floor, $parsed->apartment, $parsed->landmark,
        );

        return $this->save($order, [
            'address' => $address->toArray(),
            'address_needs_fix' => false,
            'address_fixed_at' => now(),
            ...AddressScore::of($read),
        ], 'address_fixed', null, ['channel' => 'whatsapp', 'confidence' => $read->confidence->score], 'address_captured');
    }

    /**
     * Changes the items (and optionally shipping and discount) at the customer's request (#111), before the order ships.
     * Totals are computed again; the store's later updates keep these items (`items_edited_at`) until written back.
     *
     * @param  list<OrderItemInput>  $items
     * @param  array<string, mixed>  $context  added to the timeline entry (e.g. the change request)
     */
    public function editItems(string $orderId, array $items, ?int $shipping, ?int $discount, ?string $actorId, array $context = []): Order
    {
        if ($items === []) {
            throw Problem::invalid(['items' => ['An order needs at least one item.']]);
        }

        $order = DB::transaction(function () use ($orderId, $items, $shipping, $discount, $actorId, $context): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            if (! self::editable($order->status)) {
                throw Problem::conflict('order-not-editable', 'This order has shipped or was closed: its items can no longer change.');
            }
            $subtotal = array_sum(array_map(fn (OrderItemInput $i): int => $i->total(), $items));
            $shipping ??= $order->shipping;
            $discount ??= $order->discount;
            if ($subtotal + $shipping - $discount < 0) {
                throw Problem::unprocessable('discount-too-large', 'The discount is larger than the order.');
            }
            $before = ['items' => self::lines($order->id), 'total' => $order->total];
            $total = $subtotal + $shipping - $discount;
            $order->fill([
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'discount' => $discount,
                'total' => $total,
                'cod_amount' => $order->payment_method === 'cod' ? $total : 0,
                'items_edited_at' => now(),
            ])->save();
            OrderItems::replace($order->id, $items);
            OrderTimeline::add($order->id, 'items_changed', $actorId, [
                ...$context,
                'before' => $before,
                'after' => ['items' => self::lines($order->id), 'total' => $total],
            ]);

            return $order;
        });

        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, 'updated', actorId: $actorId));
        $this->notifier->changed($order);

        return $order;
    }

    /** Items can change until the order ships. */
    public static function editable(OrderStatus $status): bool
    {
        return $status->isPendingConfirmation() || in_array($status, [OrderStatus::Confirmed, OrderStatus::ReadyToShip], true);
    }

    /**
     * A courier's tracking update (#113, the Couriers module): the delivery status moves forward only, and the order
     * follows (shipped, delivered, returned; through shipped when a confirmed order is reported delivered at once).
     * False when the update is late or repeated.
     */
    public function recordDelivery(string $orderId, DeliveryStatus $status, string $by): bool
    {
        $result = DB::transaction(function () use ($orderId, $status, $by): ?array {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            if (! $status->follows($order->delivery_status)) {
                return null;
            }
            $from = $order->status;
            $target = $status->orderStatus();
            $path = match (true) {
                $from === $target => [],
                $from->canMoveTo($target) => [$target],
                $from->canMoveTo(OrderStatus::Shipped) && OrderStatus::Shipped->canMoveTo($target) => [OrderStatus::Shipped, $target],
                default => [], // cancelled, or already further: only the delivery status is kept
            };
            foreach ($path as $to) {
                OrderTimeline::add($order->id, 'status_changed', null, ['from' => $order->status->value, 'to' => $to->value, 'channel' => 'courier', 'by' => $by]);
                $order->status = $to;
                $column = $to->timestampColumn();
                if ($column !== null) {
                    $order->{$column} = now();
                }
            }
            $order->fill(['delivery_status' => $status, 'delivery_status_at' => now()])->save();
            OrderTimeline::add($order->id, 'delivery_status', null, ['status' => $status->value, 'by' => $by]);

            return [$order, $from];
        });

        if ($result === null) {
            return false;
        }
        /** @var Order $order */
        [$order, $from] = $result;
        if ($order->status !== $from) {
            $this->events->publish(new OrderChanged($order->workspace_id, $order->id, 'status_changed', $from, $order->status));
        }
        $this->events->publish(new OrderDeliveryChanged($order->workspace_id, $order->id, $status, $by));
        $this->notifier->changed($order);

        return true;
    }

    /** A shipment was booked with a courier (#113): its name, tracking number and link go on the order. */
    public function setTracking(string $orderId, string $courier, string $trackingNumber, ?string $trackingUrl, ?string $actorId): Order
    {
        return $this->save(Order::query()->findOrFail($orderId), [
            'courier' => $courier, 'tracking_number' => $trackingNumber, 'tracking_url' => $trackingUrl,
        ], 'shipment_created', $actorId, ['courier' => $courier, 'tracking_number' => $trackingNumber]);
    }

    /** @return list<array{title: string, variant: string|null, quantity: int, unit_price: int}> */
    private static function lines(string $orderId): array
    {
        return array_values(OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()
            ->map(fn (OrderItem $i): array => ['title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity, 'unit_price' => $i->unit_price])->all());
    }

    public function flagAddress(Order $order, bool $needsFix, ?string $actorId): Order
    {
        return $this->save($order, ['address_needs_fix' => $needsFix], $needsFix ? 'address_flagged' : 'address_unflagged', $actorId);
    }

    public function note(Order $order, ?string $note, ?string $actorId): Order
    {
        return $this->save($order, ['note' => $note], 'note_changed', $actorId);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>|null  $data
     * @param  string|null  $timelineType  the timeline entry, when it differs from the event
     */
    private function save(Order $order, array $changes, string $event, ?string $actorId, ?array $data = null, ?string $timelineType = null): Order
    {
        $order->fill($changes);
        if (! $order->isDirty()) {
            return $order;
        }

        DB::transaction(function () use ($order, $event, $actorId, $data, $timelineType): void {
            $order->save();
            OrderTimeline::add($order->id, $timelineType ?? $event, $actorId, $data);
        });

        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, $event === 'address_fixed' ? 'address_fixed' : 'updated', actorId: $actorId));
        $this->notifier->changed($order);

        return $order;
    }
}
