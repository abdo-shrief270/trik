<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Profit\Application\FxRates;
use Modules\Profit\Domain\Currency;
use Modules\Workspaces\Application\WorkspaceLocale;

/** The seller's exchange rates into the workspace's currency (#222). */
final class FxRateController
{
    public function index(FxRates $rates, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        return response()->json(['data' => $rates->list(), 'meta' => ['currency' => $locale->get($tenant->require())['currency']]]);
    }

    public function store(Request $request, FxRates $rates, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $ws = $tenant->require();
        $in = $request->validate([
            'currency' => ['required', ...Input::CURRENCY],
            'effective_from' => ['required', ...Input::DAY],
            'rate' => ['required', 'string', 'max:20'],
        ]);
        $micros = Currency::rateMicros((string) $in['rate']);
        if ($micros === null) {
            throw Problem::invalid(['rate' => ['Use a positive decimal with at most 6 decimals, e.g. 50.25.']]);
        }
        if ($in['currency'] === $locale->get($ws)['currency']) {
            throw Problem::invalid(['currency' => ['This is the workspace\'s own currency.']]);
        }

        return response()->json(['data' => $rates->set($ws, (string) $in['currency'], (string) $in['effective_from'], $micros, Input::userId($request))]);
    }

    public function destroy(string $currency, string $day, FxRates $rates, TenantContext $tenant): Response
    {
        if (! $rates->delete($tenant->require(), $currency, $day)) {
            throw Problem::notFound();
        }

        return response()->noContent();
    }
}
