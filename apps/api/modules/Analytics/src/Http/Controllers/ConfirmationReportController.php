<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Orders\Application\ConfirmationStats;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The confirmation report (#142): confirmation rate, time to confirm, who confirmed, why orders were cancelled, for
 * COD orders placed between two days of the shop's own time zone (the last 30 by default, a year at most).
 */
final class ConfirmationReportController
{
    public function show(Request $request, ConfirmationStats $stats, WorkspaceLocale $locale, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $tz = $locale->timezone($tenant->require());
        $to = isset($in['to']) ? Carbon::createFromFormat('Y-m-d', $in['to'], $tz) : Carbon::now($tz);
        if ($to === null) {
            throw Problem::invalid(['to' => ['Use YYYY-MM-DD.']]);
        }
        $from = isset($in['from']) ? Carbon::createFromFormat('Y-m-d', $in['from'], $tz) : $to->copy()->subDays(29);
        if ($from === null) {
            throw Problem::invalid(['from' => ['Use YYYY-MM-DD.']]);
        }
        $from = $from->startOfDay();
        $to = $to->copy()->endOfDay();
        if ($from->gt($to) || $from->diffInDays($to) > 366) {
            throw Problem::invalid(['from' => ['Pick a start before the end, at most a year apart.']]);
        }

        return response()->json(['data' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'timezone' => $tz,
            // to the start of the next day, not included: an order of the day's last second counts
            ...$stats->report($from->copy()->utc(), $to->copy()->addDay()->startOfDay()->utc(), $tz),
        ]]);
    }
}
