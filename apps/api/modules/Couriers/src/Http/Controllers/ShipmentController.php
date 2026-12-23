<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Application\Rescues;
use Modules\Couriers\Application\Shipments;
use Modules\Couriers\Application\Suggestions;
use Modules\Couriers\Infrastructure\Models\OrderMessage;
use Modules\Couriers\Infrastructure\Models\Rescue;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Models\ShipmentEvent;
use Modules\Orders\Application\OrderReader;

/** An order's shipment (#113, #195, #196, #204): booking, its tracking, label, reschedule, address, suggestion. */
final class ShipmentController
{
    public function show(string $order, OrderReader $orders, Shipments $shipments, CustomerUpdates $updates, Rescues $rescues): JsonResponse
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
            'rescues' => array_map(fn (Rescue $r): array => $r->toApi(), $rescues->forOrder($found->id)),
        ]]);
    }

    /** Books the delivery with a courier; one per order (200 with the existing one). */
    public function store(Request $request, string $order, Shipments $shipments, TenantContext $tenant): JsonResponse
    {
        $couriers = Features::enabled('couriers', $tenant->require());
        $data = $request->validate([
            // without the couriers flag: the courier by key, as before accounts existed
            'provider' => [$couriers ? 'sometimes' : 'required', 'string', 'max:32'],
            'account_id' => $couriers ? ['sometimes', 'uuid'] : ['prohibited'],
            'override_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        [$shipment, $created] = $shipments->book($order, $data['account_id'] ?? null, $data['provider'] ?? null, self::actor($request), $data['override_reason'] ?? null);

        return response()->json(['data' => $shipment->toApi()], $created ? 201 : 200);
    }

    /** The order's label: the courier's PDF, else Trik's; `?format=html` a printable page with the full address. */
    public function label(Request $request, string $order, OrderReader $orders, Shipments $shipments): Response
    {
        $found = $orders->find($order) ?? throw Problem::notFound();
        if ($request->query('format') === 'html') {
            [$shipment] = $shipments->forOrder($found->id);
            if ($shipment === null || ! $shipment->isBooked()) {
                throw Problem::unprocessable('not-shipped', 'This order has no shipment yet.', ['order_ids' => [$found->id]]);
            }

            return LabelPage::render([$shipments->labelFields($shipment, $found)]);
        }

        return self::pdf($shipments->labels([$found->id]), 'label-'.$found->number);
    }

    /** Many labels in one PDF (#195). */
    public function labels(Request $request, Shipments $shipments, OrderReader $orders): Response
    {
        $data = $request->validate(['order_ids' => ['required', 'array', 'min:1', 'max:100'], 'order_ids.*' => ['uuid', 'distinct'], 'format' => ['sometimes', 'in:pdf,html']]);
        /** @var list<string> $ids */
        $ids = array_values($data['order_ids']);
        if (($data['format'] ?? 'pdf') === 'html') {
            $found = $orders->many($ids);
            $fields = [];
            foreach (Shipment::query()->whereIn('order_id', $ids)->where('kind', 'delivery')->where('booking_state', Shipment::BOOKED)->get() as $s) {
                $fields[] = $shipments->labelFields($s, $found[$s->order_id] ?? null);
            }

            return LabelPage::render($fields);
        }

        return self::pdf($shipments->labels($ids), 'labels-'.now()->format('Ymd-His'));
    }

    public function reschedule(Request $request, string $order, Shipments $shipments): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after:today', 'before:+15 days']]);
        $shipment = $shipments->reschedule($order, new DateTimeImmutable($data['date']), self::actor($request));

        return response()->json(['data' => $shipment->toApi()]);
    }

    public function address(Request $request, string $order, Shipments $shipments): JsonResponse
    {
        return response()->json(['data' => $shipments->pushAddress($order, self::actor($request))->toApi()]);
    }

    public function suggestion(string $order, Suggestions $suggestions): JsonResponse
    {
        return response()->json(['data' => $suggestions->forOrder($order)->toApi()]);
    }

    private static function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9_.-]/', '', $name).'.pdf"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
