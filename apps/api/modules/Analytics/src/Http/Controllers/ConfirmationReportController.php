<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Analytics\Application\PilotReport;
use Modules\Orders\Application\ConfirmationStats;

/**
 * The confirmation report (#142): confirmation rate, time to confirm, who confirmed, why orders were cancelled, for
 * COD orders placed between two Cairo days (the last 30 by default, a year at most).
 */
final class ConfirmationReportController
{
    public function show(Request $request, ConfirmationStats $stats): JsonResponse
    {
        $in = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $tz = PilotReport::TIMEZONE;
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
            ...$stats->report($from->copy()->utc(), $to->copy()->utc(), $tz),
        ]]);
    }
}
