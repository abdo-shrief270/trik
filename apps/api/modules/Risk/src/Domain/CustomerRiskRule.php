<?php

declare(strict_types=1);

namespace Modules\Risk\Domain;

/**
 * Customer-level risk (#79), from the customer's history with this seller: refused at the door at least $minRefused
 * times, or a refusal rate of $rate or more over at least $minFinished orders that reached the door.
 */
final class CustomerRiskRule
{
    /** @return array{refused: int, finished: int, rate: float}|null the evidence when the customer is flagged */
    public static function refusals(int $refused, int $finished, int $minRefused, float $rate, int $minFinished): ?array
    {
        if ($refused <= 0 || $finished <= 0) {
            return null;
        }
        $actual = round($refused / $finished, 3);
        $flagged = $refused >= max(1, $minRefused) || ($finished >= max(1, $minFinished) && $actual >= $rate);

        return $flagged ? ['refused' => $refused, 'finished' => $finished, 'rate' => $actual] : null;
    }
}
