<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Confirmation\Application\Attempts;
use Modules\Confirmation\Application\DepositFlow;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderPresenter;
use Modules\Orders\Application\OrderReader;
use Modules\Workspaces\Application\AuditLog;

/** An order's ladder (#194), releasing a hold (#190, #198), and an agent asking for a deposit (#191). */
final class PowerupController
{
    public function attempts(string $order, OrderReader $orders, Attempts $attempts): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }
        $log = $attempts->forOrder($order);

        return response()->json(['data' => $log['attempts'], 'meta' => ['cost_micros' => $log['cost_micros'], 'cost_egp' => $log['cost_egp']]]);
    }

    public function releaseHold(Request $request, string $order, OrderReader $orders, ManageOrder $manage, OrderPresenter $presenter, AuditLog $audit, TenantContext $tenant): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $actor = (string) $request->user()?->getAuthIdentifier();
        $manage->releaseHold($order, $actor, $data['note'] ?? null);
        $audit->workspace($tenant->require(), 'orders.hold_released', $actor, null, ['order_id' => $order]);

        return response()->json(['data' => $presenter->byId($order)]);
    }

    public function requestDeposit(Request $request, string $order, OrderReader $orders, DepositFlow $deposits): JsonResponse
    {
        $snapshot = $orders->find($order) ?? throw Problem::notFound();
        $data = $request->validate([
            'method' => ['sometimes', 'in:link,manual'],
            'mode' => ['sometimes', 'in:fixed,percent', 'required_with:value'],
            'value' => ['sometimes', 'integer', 'min:1', 'max:100000000', 'required_with:mode'],
        ]);
        if (($data['mode'] ?? null) === 'percent' && (int) $data['value'] > 100) {
            throw Problem::invalid(['value' => ['A share is 1 to 100 percent.']]);
        }
        [$deposit] = $deposits->request($snapshot, 'agent', (string) $request->user()?->getAuthIdentifier(), $data);

        return response()->json(['data' => $deposit], 201);
    }
}
