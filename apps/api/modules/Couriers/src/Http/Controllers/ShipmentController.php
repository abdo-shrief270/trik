<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Application\Shipments;
use Modules\Couriers\Infrastructure\Models\OrderMessage;
use Modules\Couriers\Infrastructure\Models\ShipmentEvent;
use Modules\Orders\Application\OrderReader;

/** An order's shipment (#113): its tracking history and what the customer was told, for the order's timeline. */
final class ShipmentController
{
    public function show(string $order, OrderReader $orders, Shipments $shipments, CustomerUpdates $updates): JsonResponse
    {
        $found = $orders->find($order) ?? throw Problem::notFound();
        [$shipment, $events] = $shipments->forOrder($found->id);

        return response()->json(['data' => [
            'order_id' => $found->id,
            'delivery_status' => $found->deliveryStatus?->value,
            'courier' => $found->courier,
            'tracking_number' => $found->trackingNumber,
            'tracking_url' => $found->trackingUrl,
            'shipment' => $shipment?->toApi(),
            'events' => array_map(fn (ShipmentEvent $e): array => $e->toApi(), $events),
            'messages' => array_map(fn (OrderMessage $m): array => $m->toApi(), $updates->forOrder($found->id)),
        ]]);
    }

    /** Books the shipment with a courier; one per order (200 with the existing one). */
    public function store(Request $request, string $order, Shipments $shipments): JsonResponse
    {
        $data = $request->validate(['provider' => ['required', 'string', 'max:32']]);
        $actor = $request->user()?->getAuthIdentifier();
        [$shipment, $created] = $shipments->book($order, $data['provider'], is_string($actor) ? $actor : null);

        return response()->json(['data' => $shipment->toApi()], $created ? 201 : 200);
    }
}
