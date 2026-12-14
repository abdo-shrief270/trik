<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\CourierProviders;
use Modules\Couriers\Application\Jobs\ApplyTrackingUpdate;
use Modules\Couriers\Infrastructure\ShipmentRouter;

/**
 * A courier's tracking webhook (#113). Kept fast: the signature is checked on the raw body, each event is routed to its
 * shipment's workspace (one indexed lookup) and queued there; nothing else happens in the request. Unknown tracking
 * numbers are counted and dropped (a shipment booked elsewhere).
 */
final class WebhookController
{
    public function __invoke(Request $request, string $provider, CourierProviders $providers, ShipmentRouter $router, TenantContext $tenant): JsonResponse
    {
        $courier = $providers->get($provider) ?? throw Problem::notFound('unknown-courier', 'Unknown courier.');
        $body = $request->getContent();

        try {
            $courier->verifyWebhook($body, $request->headers->all());
            $payload = json_decode($body, true);
            if (! is_array($payload)) {
                throw new InvalidWebhook('The body is not a JSON object.');
            }
            $updates = $courier->parseWebhook($payload);
        } catch (InvalidWebhook $e) {
            throw $e->unauthorized
                ? Problem::make(401, 'invalid-signature', $e->getMessage())
                : Problem::unprocessable('invalid-payload', $e->getMessage());
        }

        $accepted = 0;
        $unknown = 0;
        foreach ($updates as $update) {
            $route = $router->find($courier->key(), $update->trackingNumber);
            if ($route === null) {
                $unknown++;

                continue;
            }
            $tenant->run($route['workspace_id'], function () use ($courier, $update): void {
                ApplyTrackingUpdate::dispatch($courier->key(), $update->trackingNumber, $update->eventId, $update->rawStatus,
                    $update->status?->value, $update->occurredAt->format(DATE_ATOM));
            });
            $accepted++;
        }

        return response()->json(['accepted' => $accepted, 'unknown' => $unknown]);
    }
}
