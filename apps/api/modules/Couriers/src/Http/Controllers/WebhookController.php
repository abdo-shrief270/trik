<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Couriers\Application\CourierProviders;
use Modules\Couriers\Application\Jobs\ApplyTrackingUpdate;
use Modules\Couriers\Infrastructure\AccountRouter;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\ShipmentRouter;

/**
 * A courier's tracking webhook (#113, #202). Kept fast: the signature is checked on the raw body, each event is routed to
 * its shipment's workspace (one indexed lookup) and queued there; nothing else happens in the request. Unknown tracking
 * numbers are counted and dropped (a shipment booked elsewhere).
 *
 * - `/webhooks/couriers/{provider}/{account}`: a seller's account. The account finds its workspace (a definer function,
 *   ids only); the signature is checked with that account's own secret, and only that workspace's shipments move.
 * - `/webhooks/couriers/{provider}`: the installation-wide secret (the fake courier, COURIERS_FAKE_SECRET); shipments are
 *   found across workspaces by tracking number.
 */
final class WebhookController
{
    public function __invoke(Request $request, string $provider, CourierProviders $providers, ShipmentRouter $router, TenantContext $tenant): JsonResponse
    {
        $courier = $providers->get($provider) ?? throw Problem::notFound('unknown-courier', 'Unknown courier.');
        $updates = $this->read($request, $courier, null);

        $accepted = 0;
        $unknown = 0;
        foreach ($updates as $update) {
            $route = $router->find($courier->key(), $update->trackingNumber);
            if ($route === null) {
                $unknown++;

                continue;
            }
            $tenant->run($route['workspace_id'], fn () => self::queue($courier, $update));
            $accepted++;
        }

        return response()->json(['accepted' => $accepted, 'unknown' => $unknown]);
    }

    public function account(Request $request, string $provider, string $account, CourierProviders $providers, AccountRouter $router, TenantContext $tenant): JsonResponse
    {
        $courier = $providers->get($provider) ?? throw Problem::notFound('unknown-courier', 'Unknown courier.');
        $workspaceId = $router->workspaceOf($account) ?? throw Problem::notFound('unknown-account', 'Unknown courier account.');
        if ($providers->forWorkspace($workspaceId, $provider) === null) {
            throw Problem::notFound('unknown-courier', 'Unknown courier.');
        }

        return $tenant->run($workspaceId, function () use ($request, $courier, $account): JsonResponse {
            $model = Account::query()->whereKey($account)->where('provider', $courier->key())->where('status', 'active')->first()
                ?? throw Problem::notFound('unknown-account', 'Unknown courier account.');
            try {
                $secret = $model->toAccount()->webhookSecret;
            } catch (UnreadableSecret) {
                throw Problem::make(401, 'invalid-signature', 'The account\'s webhook secret can\'t be read. Make a new one.');
            }
            $updates = $this->read($request, $courier, (string) $secret);
            $known = Shipment::query()->where('provider', $courier->key())
                ->whereIn('tracking_number', array_values(array_unique(array_map(fn (TrackingUpdate $u): string => $u->trackingNumber, $updates))))
                ->pluck('tracking_number')->all();
            $accepted = 0;
            foreach ($updates as $update) {
                if (in_array($update->trackingNumber, $known, true)) {
                    self::queue($courier, $update);
                    $accepted++;
                }
            }

            return response()->json(['accepted' => $accepted, 'unknown' => count($updates) - $accepted]);
        });
    }

    /** @return list<TrackingUpdate> */
    private function read(Request $request, CourierProvider $courier, ?string $secret): array
    {
        $body = $request->getContent();
        try {
            if ($secret === '') {
                throw new InvalidWebhook('No webhook secret.', unauthorized: true);
            }
            $courier->verifyWebhook($body, $request->headers->all(), $secret);
            $payload = json_decode($body, true);
            if (! is_array($payload)) {
                throw new InvalidWebhook('The body is not a JSON object.');
            }

            return $courier->parseWebhook($payload);
        } catch (InvalidWebhook $e) {
            throw $e->unauthorized
                ? Problem::make(401, 'invalid-signature', $e->getMessage())
                : Problem::unprocessable('invalid-payload', $e->getMessage());
        }
    }

    private static function queue(CourierProvider $courier, TrackingUpdate $update): void
    {
        ApplyTrackingUpdate::dispatch($courier->key(), $update->trackingNumber, $update->eventId, $update->rawStatus,
            $update->status?->value, $update->occurredAt->format(DATE_ATOM));
    }
}
