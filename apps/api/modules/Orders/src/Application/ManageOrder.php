<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Events\EventPublisher;
use App\Support\Events\Outbox\Outbox;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderConfirmed;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\Events\OrderDepositPaid;
use Modules\Orders\Application\Events\OrderItemsSynced;
use Modules\Orders\Application\Events\OrderNeedsCall;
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
    public function __construct(private readonly EventPublisher $events, private readonly OrderNotifier $notifier, private readonly AddressScore $score, private readonly Outbox $outbox) {}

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

        if ($to === OrderStatus::Confirmed) {
            self::assertConfirmable($order);
        }

        // the contract event (order.confirmed.v1) is written to the outbox in the change's transaction (#29), and the
        // same event is published in process after commit
        $confirmed = $to === OrderStatus::Confirmed ? new OrderConfirmed($order->workspace_id, $order->id, $channel, $actorId) : null;

        $delivery = DB::transaction(function () use ($order, $from, $to, $actorId, $channel, $reason, $reasonCode, $confirmed): ?DeliveryStatus {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== $from) {
                throw Problem::conflict('order-changed', 'The order changed meanwhile. Reload it and try again.');
            }
            // a flag, a hold or a deposit request that landed between the check above and this lock still blocks (#190, #191)
            if ($to === OrderStatus::Confirmed) {
                self::assertConfirmable($locked);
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

            if ($confirmed !== null) {
                $this->outbox->record($confirmed);
            }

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
        if ($confirmed !== null) {
            $this->events->publish($confirmed);
        }
        if ($delivery !== null) {
            $this->events->publish(new OrderDeliveryChanged($order->workspace_id, $order->id, $delivery, $channel, $actorId));
        }
        $this->notifier->changed($order);

        return $order;
    }

    /**
     * What stops any confirmation, whoever asks, in this order: the address, a hold, an unpaid deposit. A customer's yes
     * passes more checks first (Confirmation's ConfirmOrder).
     */
    private static function assertConfirmable(Order $order): void
    {
        if ($order->address_needs_fix) {
            throw Problem::conflict('address-needs-fix', 'Fix the delivery address before confirming this order.');
        }
        if ($order->held_at !== null) {
            throw Problem::conflict('order-on-hold', 'This order is on hold. Release it before confirming.');
        }
        if ($order->depositOutstanding()) {
            throw Problem::conflict('deposit-required', 'This order needs its deposit first: mark it received or waive it.');
        }
    }

    /**
     * The same, for other modules that hold only the order id. A customer's yes doesn't come here by itself: it goes
     * through Confirmation's ConfirmOrder (an architecture test keeps it so).
     *
     * @param  'whatsapp'|'call'|'sms'|'agent'  $channel
     */
    public function moveById(string $orderId, OrderStatus $to, ?string $actorId, string $channel, ?string $reason = null, ?CancelReason $reasonCode = null): void
    {
        $this->moveTo(Order::query()->findOrFail($orderId), $to, $actorId, $channel, $reason, $reasonCode);
    }

    /** Confirmation needs a person (no reply, a change requested…): the order joins "needs a call". */
    public function markNeedsCall(string $orderId, string $reason, ?string $actorId = null): void
    {
        $order = Order::query()->findOrFail($orderId);

        if ($order->status->isPendingConfirmation() && $order->needs_call_at === null) {
            $this->save($order, ['needs_call_at' => now(), 'needs_call_reason' => $reason], 'needs_call', $actorId, ['reason' => $reason]);
            $event = new OrderNeedsCall($order->workspace_id, $order->id, $reason, $actorId);
            DB::afterCommit(fn () => $this->events->publish($event)); // often inside the engine's transaction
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

    /**
     * Holds an order (#190 risk actions, #198 duplicates): it can't be confirmed until a person releases it. Only while
     * it waits for confirmation; false when it already is held or has moved on.
     */
    public function hold(string $orderId, string $reason): bool
    {
        $order = Order::query()->lockForUpdate()->findOrFail($orderId); // the engine's transaction: a confirm waits for it
        if ($order->held_at !== null || ! $order->status->isPendingConfirmation()) {
            return false;
        }
        $this->save($order, ['held_at' => now(), 'hold_reason' => $reason], 'order_held', null, ['reason' => $reason]);

        return true;
    }

    /** A person releases a held order: it can be confirmed again (nothing is sent). 409 `order-not-held`. */
    public function releaseHold(string $orderId, ?string $actorId, ?string $note = null): Order
    {
        $order = Order::query()->findOrFail($orderId);
        if ($order->held_at === null) {
            throw Problem::conflict('order-not-held', 'This order is not on hold.');
        }

        return $this->save($order, ['held_at' => null, 'hold_reason' => null], 'hold_released', $actorId, array_filter(['reason' => $order->hold_reason, 'note' => $note]));
    }

    /**
     * A deposit is asked for (#191): the order waits for it (`awaiting_deposit`) and can't be confirmed until it is paid or
     * waived. 409 `order-not-pending` once the order has moved past confirmation.
     *
     * @param  'whatsapp'|'call'|'sms'|'agent'  $channel
     */
    public function requireDeposit(string $orderId, int $due, ?string $actorId, string $channel = 'agent'): Order
    {
        $order = Order::query()->findOrFail($orderId);
        if (! $order->status->isPendingConfirmation()) {
            throw Problem::conflict('order-not-pending', 'This order is no longer waiting for confirmation.');
        }
        $this->save($order, ['deposit_status' => 'requested', 'deposit_due' => $due, 'deposit_paid' => null], 'deposit_requested', $actorId, ['amount' => $due, 'channel' => $channel]);

        return $order->status === OrderStatus::AwaitingDeposit ? $order : $this->moveTo($order, OrderStatus::AwaitingDeposit, $actorId, $channel);
    }

    /**
     * The deposit arrived (a gateway, or an agent with its proof, #192): the cash-on-delivery amount goes down by it.
     * Whether that confirms the order is ConfirmOrder::afterDeposit's to say (Confirmation).
     */
    public function depositPaid(string $orderId, int $paid, ?string $actorId): void
    {
        $order = DB::transaction(function () use ($orderId, $paid, $actorId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId); // an item change at the same moment waits
            $all = $order->paidSoFar() + $paid; // an earlier deposit or online payment still counts
            $cod = $order->payment_method === 'cod' ? max(0, $order->total - $all) : $order->cod_amount;
            $order->fill(['deposit_status' => 'paid', 'deposit_paid' => $paid, 'amount_paid' => $all, 'cod_amount' => $cod])->save();
            // the store hears of it through its write-back (Commerce), which says on the timeline how that went
            OrderTimeline::add($order->id, 'deposit_paid', $actorId, ['amount' => $paid, 'cod_amount' => $cod, 'store_synced' => false]);

            return $order;
        });
        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, 'updated', actorId: $actorId, part: 'payment'));
        $this->notifier->changed($order);
        $event = new OrderDepositPaid($order->workspace_id, $order->id, $paid, $order->currency, $actorId);
        DB::afterCommit(fn () => $this->events->publish($event));
    }

    /**
     * Paid through a payment link on the seller's own gateway (#215, #189; the Payments module): a prepaid discount comes
     * off the total, what was paid off the cash to collect, and an order with nothing left to collect becomes prepaid.
     * The store hears of it through its write-back (Commerce).
     */
    public function paidOnline(string $orderId, int $paid, int $discount, string $linkId): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($orderId);
        $discount = max(0, min($discount, $order->total));
        $total = $order->total - $discount;
        $all = $order->paidSoFar() + $paid;
        $cod = $order->payment_method === 'cod' ? max(0, $total - $all) : $order->cod_amount;

        return $this->save($order, [
            'discount' => $order->discount + $discount,
            'total' => $total,
            'cod_amount' => $cod,
            'amount_paid' => $all,
            'paid_discount' => (int) $order->paid_discount + $discount,
            'payment_method' => $cod === 0 ? 'prepaid' : $order->payment_method,
        ], 'paid_online', null, ['amount' => $paid, 'discount' => $discount, 'cod_amount' => $cod, 'link_id' => $linkId, 'store_synced' => false]);
    }

    /** The deposit is waived (#191): the order can be confirmed without it; it stays where it is until a person does. */
    public function depositWaived(string $orderId, ?string $actorId, string $reason): void
    {
        $this->save(Order::query()->findOrFail($orderId), ['deposit_status' => 'waived'], 'deposit_waived', $actorId, ['reason' => $reason]);
    }

    /**
     * What the duplicate and fake checks found (#198), added to what the order already has.
     *
     * @param  list<string>  $found
     * @param  array<string, mixed>  $detail  for the timeline (the other order's number, the window…)
     */
    public function addChecks(string $orderId, array $found, array $detail = []): void
    {
        $order = Order::query()->findOrFail($orderId);
        $checks = array_values(array_unique([...($order->checks ?? []), ...$found]));
        if ($found === [] || $checks === ($order->checks ?? [])) {
            return;
        }
        $this->save($order, ['checks' => $checks], 'order_checks', null, ['found' => $found, ...$detail]);
    }

    /** The risk action the order got (#190), once: its score and the threshold it met go on the timeline. */
    public function setRiskAction(string $orderId, string $action, int $score, int $threshold): void
    {
        $order = Order::query()->findOrFail($orderId);
        if ($order->risk_action === $action) {
            return;
        }
        $this->save($order, ['risk_action' => $action], 'risk_action', null, ['action' => $action, 'score' => $score, 'threshold' => $threshold]);
    }

    /**
     * Adds one line to the order (an upsell the customer accepted, #188), through the same path as a change: totals again,
     * `items_edited_at` set so a later store update keeps it until it is written back.
     *
     * @param  array<string, mixed>  $context
     */
    public function addItem(string $orderId, OrderItemInput $item, array $context = []): Order
    {
        $lines = OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()
            ->map(fn (OrderItem $i): OrderItemInput => new OrderItemInput($i->title, $i->quantity, $i->unit_price, $i->sku, $i->variant, $i->external_id))->all();

        return $this->editItems($orderId, [...array_values($lines), $item], null, null, null, $context);
    }

    /** The team goes on with an order whose stock is short (#199): the customer's yes confirms it from now on. */
    public function acceptStock(string $orderId, ?string $actorId = null): void
    {
        $order = Order::query()->findOrFail($orderId);
        if ($order->stock_accepted_at === null) {
            $this->save($order, ['stock_accepted_at' => now()], 'stock_accepted', $actorId);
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
        $merged = $this->score->localise(new Address(
            $address->raw ?? $before->raw,
            $address->governorate, $address->area, $address->street, $address->building, $address->floor, $address->apartment, $address->landmark,
            $address->hasCountry() ? $address->country : $before->country, $address->region,
        ), $order->customer_phone);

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
            $parsed->country, $parsed->region,
        );

        return $this->save($order, [
            'address' => $address->toArray(),
            'address_needs_fix' => false,
            'address_fixed_at' => now(),
            ...$this->score->withBranch(AddressScore::of($read), $address),
        ], 'address_fixed', null, ['channel' => 'whatsapp', 'confidence' => $read->confidence->score], 'address_captured');
    }

    /**
     * Changes the items (and optionally shipping and discount) at the customer's request (#111), before the order ships.
     * Totals are computed again; what the customer paid stays paid, and a costlier order collects the rest, also when it was
     * prepaid. The store's later updates keep these items (`items_edited_at`) until it has them (`itemsSynced`): what it
     * had before is kept meanwhile (`items_base`).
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
            // paid in the store in full: what it had to pay then is what was paid
            $paid = $order->payment_method === 'cod' ? $order->paidSoFar() : max($order->paidSoFar(), $order->amount_paid === null ? $order->total : 0);
            $cod = max(0, $total - $paid);
            if (! $order->itemsAwaitStore()) {
                $order->items_base = ['lines' => OrderItems::lines($order->id), 'shipping' => $order->shipping];
            }
            $order->fill([
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'discount' => $discount,
                'total' => $total,
                'cod_amount' => $cod,
                'amount_paid' => $paid === 0 ? $order->amount_paid : $paid,
                // a store that says no amount goes on saying "paid": it means this much, not what is added now
                'store_paid' => $order->payment_method === 'cod' ? $order->store_paid : $paid,
                'payment_method' => $cod > 0 ? 'cod' : $order->payment_method,
                'items_edited_at' => now(),
                'items_synced_at' => null,
            ])->save();
            OrderItems::replace($order->id, $items);
            OrderTimeline::add($order->id, 'items_changed', $actorId, [
                ...$context,
                'before' => $before,
                'after' => ['items' => self::lines($order->id), 'total' => $total],
            ]);

            return $order;
        });

        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, 'updated', actorId: $actorId, part: 'items'));
        $this->notifier->changed($order);

        return $order;
    }

    /**
     * The store has the items of this edit (#116): from now on its updates are followed again. When they were changed
     * again meanwhile, what was just written is what the store has now, and the newer change is still to be written.
     */
    public function itemsSynced(string $orderId, ItemsEdit $written): void
    {
        $order = DB::transaction(function () use ($orderId, $written): ?Order {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if ($order === null || ! $order->itemsAwaitStore()) {
                return null;
            }
            if (OrderReader::itemsVersion($order, OrderItems::lines($order->id)) !== $written->version) {
                $order->fill(['items_base' => ['lines' => $written->lines, 'shipping' => $written->shipping]])->save();

                return null;
            }
            $order->fill(['items_synced_at' => now(), 'items_base' => null])->save();

            return $order;
        });
        if ($order !== null) {
            $this->events->publish(new OrderItemsSynced($order->workspace_id, $order->id));
            $this->notifier->changed($order);
        }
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
        // an address change that moved the order to another branch, or out of its branch, says so on the timeline (#291)
        $branch = AddressScore::branchChange($order);
        $data = $branch === [] ? $data : [...($data ?? []), ...$branch];

        DB::transaction(function () use ($order, $event, $actorId, $data, $timelineType): void {
            $order->save();
            OrderTimeline::add($order->id, $timelineType ?? $event, $actorId, $data);
        });

        $this->events->publish(new OrderChanged($order->workspace_id, $order->id, $event === 'address_fixed' ? 'address_fixed' : 'updated', actorId: $actorId,
            part: $event === 'paid_online' ? 'payment' : null));
        $this->notifier->changed($order);

        return $order;
    }
}
