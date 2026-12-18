<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\RegionRule;
use Modules\Couriers\Application\CourierScorecard;
use Modules\Couriers\Application\Suggestions;

/** The courier scorecard by zone (#203) and how often suggestions were overridden (#204). */
final class ScorecardController
{
    public function __invoke(Request $request, CourierScorecard $scorecard, Suggestions $suggestions): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'governorate' => ['sometimes', 'string', 'max:8', new RegionRule('')], // a governorate or a Gulf region (#296)
            'group' => ['sometimes', Rule::in(['courier', 'governorate', 'area'])],
            'provider' => ['sometimes', 'string', 'max:32'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->addDay() : CarbonImmutable::now()->addDay()->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(90);
        if ($from >= $to || $from->diffInDays($to) > 366) {
            throw Problem::invalid(['from' => ['The period is a day to a year.']]);
        }

        return response()->json([
            'data' => $scorecard->rows($from, $to, $data['governorate'] ?? null, $data['group'] ?? 'governorate', $data['provider'] ?? null),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(), 'suggestions' => $suggestions->overrideStats($from, $to)],
        ]);
    }
}
