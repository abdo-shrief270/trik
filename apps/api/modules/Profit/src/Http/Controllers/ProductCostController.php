<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Profit\Application\ProductCosts;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Product costs per SKU with their dates (#221), one by one or from a spreadsheet. */
final class ProductCostController
{
    public function index(Request $request, ProductCosts $costs): JsonResponse
    {
        $in = $request->validate(['sku' => ['sometimes', 'string', 'max:100']]);

        return $costs->page($request, isset($in['sku']) ? (string) $in['sku'] : null);
    }

    public function store(Request $request, ProductCosts $costs, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $ws = $tenant->require();
        $in = $request->validate([
            'sku' => ['required', 'string', 'max:100', 'regex:/\S/'],
            'cost' => ['required', 'integer', 'min:0', 'max:10000000000'],
            'currency' => ['sometimes', ...Input::CURRENCY],
            'effective_from' => ['sometimes', ...Input::DAY],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        ['timezone' => $tz, 'currency' => $currency] = $locale->get($ws);

        return response()->json(['data' => $costs->add(
            $ws, trim((string) $in['sku']), (int) $in['cost'], (string) ($in['currency'] ?? $currency),
            (string) ($in['effective_from'] ?? Input::today($tz)), isset($in['note']) ? (string) $in['note'] : null, Input::userId($request),
        )], 201);
    }

    public function destroy(string $cost, ProductCosts $costs, TenantContext $tenant): Response
    {
        if (! $costs->delete($tenant->require(), $cost)) {
            throw Problem::notFound();
        }

        return response()->noContent();
    }

    public function import(Request $request, ProductCosts $costs, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $ws = $tenant->require();
        $contents = Input::csv($request);
        ['timezone' => $tz, 'currency' => $currency] = $locale->get($ws);

        return response()->json(['data' => $costs->import($ws, $contents, $currency, Input::today($tz), Input::userId($request))]);
    }
}
