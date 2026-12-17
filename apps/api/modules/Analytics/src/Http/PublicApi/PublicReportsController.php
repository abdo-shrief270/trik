<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Analytics\Application\Reports;

/**
 * Reports through the public API (#284, `reports:read`): the dashboard (today, this week, this month) and the order
 * funnel for a period, the same numbers as Reports in the app. Team performance stays in the app (it names people).
 */
final class PublicReportsController
{
    public function dashboard(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = PublicInput::query($request, ['source' => ['sometimes', 'string', 'max:20']]);

        return response()->json(['data' => $reports->dashboard($tenant->require(), isset($in['source']) ? (string) $in['source'] : null)]);
    }

    public function funnel(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = PublicInput::query($request, ['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d'], 'by' => ['sometimes', Rule::in(Reports::GROUPS)]]);
        $range = $reports->range($tenant->require(), isset($in['from']) ? (string) $in['from'] : null, isset($in['to']) ? (string) $in['to'] : null);

        return response()->json(['data' => $reports->funnel($range, Reports::group(isset($in['by']) ? (string) $in['by'] : null))]);
    }
}
