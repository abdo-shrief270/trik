<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Couriers\Application\Handoffs;

/** Bulk handoff (#195): many confirmed orders to couriers, one job per order; poll the handoff for the results. */
final class HandoffController
{
    public function store(Request $request, Handoffs $handoffs): JsonResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:'.Handoffs::MAX],
            'order_ids.*' => ['uuid', 'distinct'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $actor = $request->user()?->getAuthIdentifier();
        $handoff = $handoffs->start(array_values($data['order_ids']), $data['account_id'] ?? null, is_string($actor) ? $actor : null);

        return response()->json(['data' => $handoffs->find($handoff->id)->toApi()], 202);
    }

    public function show(string $handoff, Handoffs $handoffs): JsonResponse
    {
        return response()->json(['data' => $handoffs->find($handoff)->toApi()]);
    }
}
