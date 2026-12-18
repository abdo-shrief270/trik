<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/**
 * How couriers are compared for a place (#203, #204). Rates over finished shipments (delivered or returned); a courier
 * with fewer than `$minShipments` finished there isn't compared at that level.
 */
final class ScoreCard
{
    /**
     * The score a suggestion ranks by: the delivery rate, less a little for each day it takes beyond two and for each
     * week its cash takes to settle. Rates matter most; days break near-ties.
     */
    public static function score(float $deliveryRate, ?float $avgDays, ?float $settlementDays): float
    {
        $score = $deliveryRate * 100;
        if ($avgDays !== null) {
            $score -= max(0.0, $avgDays - 2.0) * 1.5;
        }
        if ($settlementDays !== null) {
            $score -= max(0.0, $settlementDays / 7.0) * 1.0;
        }

        return round($score, 2);
    }

    public static function rate(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part / $whole, 4);
    }
}
