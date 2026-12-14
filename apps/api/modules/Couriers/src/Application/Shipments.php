<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Application\Contracts\ShipmentRequest;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Models\ShipmentEvent;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\OrderStatus;

/**
 * Shipments booked with a courier (#113) and their tracking. A tracking update is kept once (the provider's event id),
 * moves the shipment's status forward, and hands the delivery status to Orders (ManageOrder::recordDelivery), which
 * moves the order and announces it (OrderDeliveryChanged → the customer's update). All methods run inside the workspace.
 */
final class Shipments
{
    public function __construct(
        private readonly CourierProviders $providers,
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Books the order's shipment with a courier. One per order: an existing one is returned as it is.
     *
     * @return array{0: Shipment, 1: bool} the shipment, and whether it was booked now
     */
    public function book(string $orderId, string $providerKey, ?string $actorId): array
    {
        // the order first: another workspace's order is a 404 whatever the courier (never a hint that it exists)
        $this->orders->find($orderId) ?? throw Problem::notFound();
        $provider = $this->providers->get($providerKey) ?? throw Problem::invalid(['provider' => ['No such courier is available.']]);

        return DB::transaction(function () use ($orderId, $provider, $actorId): array {
            $order = $this->orders->find($orderId) ?? throw Problem::notFound();
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['couriers-shipment:'.$orderId]);
            $existing = Shipment::query()->where('order_id', $orderId)->first();
            if ($existing !== null) {
                return [$existing, false];
            }
            if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::ReadyToShip], true)) {
                throw Problem::conflict('order-not-ready', 'Only a confirmed order can be shipped.');
            }

            try {
                $booked = $provider->book(new ShipmentRequest(
                    $order->number, $order->customerName ?? '', $order->customerPhone, $order->address,
                    $order->isCod() ? $order->total : 0, $order->currency,
                    max(1, array_sum(array_column($this->orders->items($orderId), 'quantity'))),
                ));
            } catch (CourierRequestFailed $e) {
                throw Problem::make(502, 'courier-unavailable', 'The courier did not accept the shipment: '.$e->getMessage());
            }

            $shipment = Shipment::query()->create([
                'order_id' => $orderId,
                'provider' => $provider->key(),
                'tracking_number' => $booked->trackingNumber,
                'tracking_url' => $booked->trackingUrl,
                'created_by' => $actorId,
            ]);
            $this->manage->setTracking($orderId, $provider->name(), $booked->trackingNumber, $booked->trackingUrl, $actorId);

            return [$shipment, true];
        });
    }

    /** A courier's tracking event (queued from its webhook): kept once; the order follows when it moves forward. */
    public function track(string $provider, TrackingUpdate $update): void
    {
        DB::transaction(function () use ($provider, $update): void {
            /** @var Shipment|null $shipment */
            $shipment = Shipment::query()->where('provider', $provider)->where('tracking_number', $update->trackingNumber)->lockForUpdate()->first();
            if ($shipment === null) {
                return;
            }
            $kept = DB::table('couriers_shipment_events')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'workspace_id' => $this->tenant->require(),
                'shipment_id' => $shipment->id,
                'provider_event_id' => $update->eventId,
                'status' => $update->status?->value,
                'raw_status' => $update->rawStatus,
                'occurred_at' => $update->occurredAt,
                'created_at' => now(),
            ]);
            if ($kept === 0 || $update->status === null) {
                return; // a redelivery, or a status that changes nothing
            }
            if ($update->status->follows($shipment->status)) {
                $shipment->fill(['status' => $update->status, 'status_at' => $update->occurredAt])->save();
            }
            $this->manage->recordDelivery($shipment->order_id, $update->status, 'courier:'.$provider);
        });
    }

    /**
     * The order's shipment and its tracking history, newest first.
     *
     * @return array{0: Shipment|null, 1: list<ShipmentEvent>}
     */
    public function forOrder(string $orderId): array
    {
        $shipment = Shipment::query()->where('order_id', $orderId)->first();
        $events = $shipment === null ? [] : array_values(ShipmentEvent::query()->where('shipment_id', $shipment->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get()->all());

        return [$shipment, $events];
    }
}
