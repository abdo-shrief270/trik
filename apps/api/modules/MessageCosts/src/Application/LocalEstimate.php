<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

/**
 * Meta bills in USD; sellers think in pounds. The cost in Egyptian pounds at a configured rate
 * (`MESSAGE_COSTS_EGP_PER_USD`), always labelled as an estimate.
 */
final class LocalEstimate
{
    /** @return array{currency: 'EGP', amount_minor: int, rate_per_usd: float, estimate: true} */
    public static function egp(int $micros): array
    {
        $rate = self::rate();

        // micros / 1e6 USD × rate EGP × 100 piastres
        return ['currency' => 'EGP', 'amount_minor' => (int) round($micros * $rate / 10000), 'rate_per_usd' => $rate, 'estimate' => true];
    }

    public static function rate(): float
    {
        $rate = config('message_costs.egp_per_usd');

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : 50.0;
    }
}
