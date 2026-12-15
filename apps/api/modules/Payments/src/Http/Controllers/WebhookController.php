<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Payments\Application\DepositGateways;
use Modules\Payments\Application\Deposits;

/**
 * A deposit gateway's webhook (#191): `POST /webhooks/payments/{gateway}`. The gateway verifies its own signature; the
 * deposit (and its workspace) comes from the merchant reference, never from anything else in the body. 200 for an
 * event that changed nothing (a redelivery), so the gateway stops retrying.
 */
final class WebhookController
{
    public function __invoke(Request $request, string $gateway, DepositGateways $gateways, Deposits $deposits): JsonResponse
    {
        $driver = $gateways->get($gateway);
        if ($driver === null || ! $driver->usable()) {
            return response()->json(['error' => 'unknown gateway'], 404);
        }
        try {
            $event = $driver->webhook($request);
        } catch (InvalidArgumentException) {
            return response()->json(['error' => 'invalid'], 401);
        }

        return response()->json(['ok' => true, 'changed' => $deposits->gatewayEvent($driver->name(), $event)]);
    }
}
