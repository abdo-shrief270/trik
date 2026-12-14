<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Support\Sharding\ShardRouter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Billing\Application\Contracts\GatewayUnavailable;
use Modules\Billing\Application\Contracts\InvalidWebhook;
use Modules\Billing\Application\Gateways;
use Modules\Billing\Application\Payments;
use Modules\Billing\Infrastructure\Models\Payment;

/**
 * A gateway's notification (#149). The signature is checked first (401 otherwise); the payment it names is found on
 * its shard through `billing_payment_workspace()` (ids only), then settled inside its workspace, only if it was made
 * through this same gateway. Unknown payments answer 200 (nothing to retry); replays change nothing.
 */
final class GatewayWebhookController
{
    public function __invoke(Request $request, string $gateway, Gateways $gateways, ShardRouter $router, TenantContext $tenant, Payments $payments): JsonResponse
    {
        try {
            $event = $gateways->get($gateway)->webhook($request);
        } catch (InvalidWebhook|GatewayUnavailable) {
            return response()->json(['error' => 'invalid'], 401);
        }
        if (! Str::isUuid($event->paymentId)) {
            return response()->json(['ok' => true]);
        }
        $workspaceId = $router->first('billing-payment:'.$event->paymentId, function (Connection $db) use ($event): ?string {
            $row = $db->selectOne('select billing_payment_workspace(?) as ws', [$event->paymentId]);

            return $row?->ws !== null ? (string) $row->ws : null;
        });
        if ($workspaceId === null) {
            return response()->json(['ok' => true]);
        }

        $tenant->run($workspaceId, function () use ($event, $gateway, $payments): void {
            if (Payment::query()->whereKey($event->paymentId)->where('gateway', $gateway)->exists()) {
                $payments->fromEvent($event);
            }
        });

        return response()->json(['ok' => true]);
    }
}
