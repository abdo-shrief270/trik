<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\AddressCountries;
use Modules\Addresses\Application\WorkspaceCountries;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Domain\PhoneNumber;

/**
 * The one way an order enters Trik, from any source. Idempotent: the same (source, external id)
 * again updates the order instead of duplicating it, so store webhooks can be redelivered freely.
 *
 * On an update from a store: items, totals, courier and tracking follow the store; the status only
 * moves forward; an address an agent already fixed is kept (the agent's version wins until written back), and so are
 * items a person changed at the customer's request (#111). The delivery status (#113) only moves forward too.
 */
final class RecordOrder
{
    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly TenantContext $tenant,
        private readonly EventPublisher $events,
        private readonly OrderNotifier $notifier,
        private readonly AddressScore $score,
        private readonly AddressCountries $countries,
    ) {}

    public function handle(OrderInput $input, ?string $actorId = null): Order
    {
        // the workspace's country is read once per request or job, not once per order (bulk drains, #590 follow-up)
        $phone = PhoneNumber::fromString($input->customerPhone, app(WorkspaceCountries::class)->callingCode($this->tenant->id()))->digits;
        // a Gulf customer's address that names no country is read with their country's regions (#296)
        $address = $this->countries->localise($input->address, $phone);

        [$order, $change, $from, $delivery] = DB::transaction(function () use ($input, $phone, $address, $actorId): array {
            $contactId = $this->contacts->resolve([$phone => $input->customerName])[$phone];
            $externalId = $input->externalId ?? $this->nextChatNumber();

            /** @var Order|null $existing */
            $existing = Order::query()->where('source', $input->source)->where('external_id', $externalId)->lockForUpdate()->first();

            if ($existing === null) {
                $delivery = $input->deliveryStatus ?? DeliveryStatus::fromOrderStatus($input->status ?? OrderStatus::New);
                $order = Order::query()->create([
                    'contact_id' => $contactId,
                    'source' => $input->source,
                    'external_id' => $externalId,
                    'number' => $input->number ?? $externalId,
                    'status' => $input->status ?? OrderStatus::New,
                    'customer_phone' => $phone,
                    'customer_name' => $input->customerName,
                    'address' => $address->toArray(),
                    ...$this->score->columns($address),
                    ...($input->checks !== [] ? ['checks' => $input->checks] : []),
                    'placed_at' => $input->placedAt,
                    'note' => $input->note,
                    'conversation_id' => $input->conversationId,
                    ...($input->stockAccepted ? ['stock_accepted_at' => now()] : []),
                    'delivery_status' => $delivery,
                    'delivery_status_at' => $delivery === null ? null : now(),
                    ...$this->money($input),
                    ...$this->delivery($input),
                ]);
                OrderItems::replace($order->id, $input->items);
                OrderTimeline::add($order->id, 'created', $actorId, array_filter([
                    'source' => $input->source->value, 'total' => $order->total, 'conversation_id' => $input->conversationId,
                ], fn (mixed $v): bool => $v !== null));
                foreach ($input->decisions as $decision) {
                    OrderTimeline::add($order->id, $decision['type'], $actorId, $decision['data']);
                }

                // recorded, but no "delivered" message for an order that arrives already delivered (a store backfill)
                return [$order, 'created', null, null];
            }

            $from = $existing->status;
            // items a person changed at the customer's request (#111) are kept, with their totals, like a fixed address
            $keepItems = $existing->items_edited_at !== null;
            $existing->fill([...($keepItems ? [] : $this->money($input)), ...$this->delivery($input)]);
            if ($existing->deposit_status === 'paid' && $existing->payment_method === 'cod') {
                $existing->cod_amount = max(0, $existing->total - (int) $existing->deposit_paid); // a paid deposit stays deducted (#191)
            }
            // compared as values: jsonb hands keys back in its own order, which is not a change
            if ($existing->address_fixed_at === null && $existing->deliveryAddress()->toArray() != $address->toArray()) {
                $existing->address = $address->toArray();
                $existing->fill($this->score->columns($address));
            }
            if ($input->status !== null && $existing->status->canMoveTo($input->status)) {
                $existing->status = $input->status;
                $column = $input->status->timestampColumn();
                if ($column !== null) {
                    $existing->{$column} = now();
                }
            }

            $delivery = $this->deliveryStatus($existing, $input->deliveryStatus ?? ($existing->status !== $from ? DeliveryStatus::fromOrderStatus($existing->status) : null));

            if (! $existing->isDirty()) {
                return [$existing, null, null, null];
            }

            // the store's new address moved the order to another branch, or out of its branch (#291): on the timeline
            $branch = AddressScore::branchChange($existing);
            $existing->save();
            if (! $keepItems) {
                OrderItems::replace($existing->id, $input->items);
            }
            $statusChanged = $existing->status !== $from;
            OrderTimeline::add($existing->id, $statusChanged ? 'status_changed' : 'updated', $actorId, [...($statusChanged
                ? ['from' => $from->value, 'to' => $existing->status->value, 'by' => $input->source->value]
                : ['by' => $input->source->value]), ...$branch]);
            if ($delivery !== null) {
                OrderTimeline::add($existing->id, 'delivery_status', null, ['status' => $delivery->value, 'by' => $input->source->value]);
            }

            return [$existing, $statusChanged ? 'status_changed' : 'updated', $statusChanged ? $from : null, $delivery];
        });

        if ($change !== null) {
            $this->events->publish(new OrderChanged($order->workspace_id, $order->id, $change, $from, $from !== null ? $order->status : null, $actorId, $input->source === OrderSource::Chat ? null : $input->source->value));
            if ($delivery !== null) {
                $this->events->publish(new OrderDeliveryChanged($order->workspace_id, $order->id, $delivery, $input->source->value));
            }
            $this->notifier->changed($order);
        }

        return $order;
    }

    /** Moves the delivery status forward when $to follows the current one; returns it when it changed. */
    private function deliveryStatus(Order $order, ?DeliveryStatus $to): ?DeliveryStatus
    {
        if ($to === null || ! $to->follows($order->delivery_status)) {
            return null;
        }
        $order->delivery_status = $to;
        $order->delivery_status_at = now();

        return $to;
    }

    /** Chat orders are numbered per workspace: 1001, 1002, … (serialised per workspace). */
    private function nextChatNumber(): string
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['orders-number:'.$this->tenant->require()]);
        $last = Order::query()->where('source', OrderSource::Chat)->max(DB::raw('external_id::bigint'));

        return (string) (max(1000, is_numeric($last) ? (int) $last : 1000) + 1);
    }

    /** @return array<string, int|string> */
    private function money(OrderInput $input): array
    {
        return [
            'payment_method' => $input->paymentMethod,
            'currency' => $input->currency,
            'subtotal' => $input->subtotal(),
            'shipping' => $input->shipping,
            'discount' => $input->discount,
            'total' => $input->grandTotal(),
            'cod_amount' => $input->codAmount(),
        ];
    }

    /** @return array<string, string|null> */
    private function delivery(OrderInput $input): array
    {
        return array_filter([
            'courier' => $input->courier,
            'tracking_number' => $input->trackingNumber,
            'tracking_url' => $input->trackingUrl,
        ], fn (?string $v): bool => $v !== null);
    }
}
