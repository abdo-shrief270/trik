<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/**
 * The seller's risk thresholds (#190) → the action an order gets: the strongest one its score meets (hold, then call,
 * then deposit). A threshold left null is off; no score, no action.
 */
final class RiskActionRule
{
    public const array ORDER = ['hold', 'call', 'deposit'];

    /** @return array{0: 'hold'|'call'|'deposit', 1: int}|null the action and the threshold it met */
    public static function decide(?int $score, ?int $depositAt, ?int $callAt, ?int $holdAt): ?array
    {
        if ($score === null) {
            return null;
        }
        foreach (['hold' => $holdAt, 'call' => $callAt, 'deposit' => $depositAt] as $action => $at) {
            if ($at !== null && $score >= $at) {
                return [$action, $at];
            }
        }

        return null;
    }

    /** A stronger action than the one an order already has (a score that rose); never a weaker one. */
    public static function stronger(string $candidate, ?string $current): bool
    {
        if ($current === null) {
            return true;
        }

        return array_search($candidate, self::ORDER, true) < array_search($current, self::ORDER, true);
    }
}
