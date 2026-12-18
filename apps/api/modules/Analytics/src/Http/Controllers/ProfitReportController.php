<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Analytics\Application\Reports;
use Modules\Profit\Application\ProfitReport;

/**
 * Profit dashboards (#223) and results per ad (#224): the Profit module computes and rolls up, the reports read here.
 * Owners and admins (`profit.finance.read`); behind `profit` (and `ad_spend` for ads).
 */
final class ProfitReportController
{
    public function profit(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate([
            'from' => ['sometimes', 'string'], 'to' => ['sometimes', 'string'],
            'by' => ['sometimes', 'string', Rule::in(ProfitReport::GROUPS)],
        ]);
        $ws = $tenant->require();
        $range = $reports->range($ws, $in['from'] ?? null, $in['to'] ?? null);

        return response()->json(['data' => $reports->profit($ws, $range, (string) ($in['by'] ?? 'day'))]);
    }

    public function ads(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate(['from' => ['sometimes', 'string'], 'to' => ['sometimes', 'string']]);
        $ws = $tenant->require();
        $range = $reports->range($ws, $in['from'] ?? null, $in['to'] ?? null, 92);

        return response()->json(['data' => $reports->ads($ws, $range)]);
    }
}
