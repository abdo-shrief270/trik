<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Application\ProfitDays;
use Modules\Profit\Application\ProfitReport;
use Modules\Profit\Application\Recompute;

/** One order's true profit and its parts (#220). Computed on first read when its day hasn't been computed yet. */
final class OrderProfitController
{
    public function show(string $order, ProfitReport $report, OrderCostInputs $orders, ProfitDays $days, Recompute $recompute, TenantContext $tenant): JsonResponse
    {
        $ws = $tenant->require();
        $profit = $report->order($order);
        if ($profit === null) {
            $placed = $orders->placedAt($order);
            if ($placed === null) {
                throw Problem::notFound();
            }
            $days->compute($ws, $recompute->dayOf($ws, $placed));
            $profit = $report->order($order) ?? throw Problem::notFound();
        }

        return response()->json(['data' => $profit]);
    }
}
