<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Application\ResponseTargets;

/** Response times for the reports (#231): overdue now, targets missed and the average first response in a period. */
final class ResponseStatsController
{
    public function __invoke(Request $request, ConversationRouting $conversations, ResponseTargets $targets): JsonResponse
    {
        $request->validate(['from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date']]);
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString()) : now();
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString()) : $to->copy()->subDays(7);
        if ($from > $to || $from->diffInDays($to) > 92) {
            throw Problem::invalid(['from' => ['Give a period of at most 92 days, from before to.']]);
        }

        return response()->json(['data' => [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'breached' => $targets->breaches($from, $to),
            ...$conversations->responseStats($from, $to),
        ]]);
    }
}
