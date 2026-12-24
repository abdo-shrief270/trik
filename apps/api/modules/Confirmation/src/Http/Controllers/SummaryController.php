<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Cache\BriefAnswer;
use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Modules\Orders\Application\BoardFacets;
use Modules\Payments\Application\Deposits;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The numbers around the confirmation board (W3): the open orders by risk band and by city, and the deposits collected
 * today (the workspace's own day). Counts and amounts only; kept a few seconds, so a busy team asks the database once.
 */
final class SummaryController
{
    public const int CACHE_SECONDS = 10;

    public function __invoke(TenantContext $tenant, BoardFacets $facets, Deposits $deposits, WorkspaceLocale $locale): JsonResponse
    {
        $ws = $tenant->require();
        $risk = Features::enabled('risk', $ws);
        $takesDeposits = Features::enabled('deposits', $ws);

        /** @var array<string, mixed> $data */
        $data = BriefAnswer::remember('confirmation:summary:'.$ws.':'.($risk ? 'r' : '').($takesDeposits ? 'd' : ''), self::CACHE_SECONDS, function () use ($ws, $risk, $takesDeposits, $facets, $deposits, $locale): array {
            $open = $facets->open();
            $today = CarbonImmutable::now($locale->timezone($ws))->startOfDay();

            return [
                'open' => $open['open'],
                'risk' => $risk ? $open['risk'] : null,
                'risk_bands' => $risk ? $open['risk_bands'] : null,
                'governorates' => $open['governorates'],
                'deposits_today' => $takesDeposits ? $deposits->collected($today->utc(), $today->addDay()->startOfDay()->utc()) : null,
            ];
        });

        return response()->json(['data' => $data]);
    }
}
