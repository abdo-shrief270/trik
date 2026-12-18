<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Profit\Application\ProfitSettings;

/** The seller's cost assumptions (#220). */
final class SettingsController
{
    public function show(ProfitSettings $settings, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => $settings->present($tenant->require())]);
    }

    public function update(Request $request, ProfitSettings $settings, TenantContext $tenant): JsonResponse
    {
        $money = ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'];
        $bps = ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'];
        $data = $request->validate([
            'shipping_cost' => $money, 'return_cost' => $money, 'cod_fee_fixed' => $money,
            'cod_fee_bps' => $bps, 'payment_fee_bps' => $bps,
            'include_message_costs' => ['sometimes', 'boolean'],
        ]);
        $changes = [];
        foreach ($data as $k => $v) {
            $changes[(string) $k] = $k === 'include_message_costs' ? (bool) $v : ($v === null ? null : (int) $v);
        }

        return response()->json(['data' => $settings->update($tenant->require(), $changes, Input::userId($request))]);
    }
}
