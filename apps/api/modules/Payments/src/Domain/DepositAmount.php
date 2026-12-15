<?php

declare(strict_types=1);

namespace Modules\Payments\Domain;

use InvalidArgumentException;

/**
 * How much deposit to ask (#191): a fixed amount, or a share of the cash-on-delivery amount rounded up to a whole pound.
 * Never more than the order itself. Money in piastres.
 */
final class DepositAmount
{
    /** @param 'fixed'|'percent' $mode */
    public static function of(string $mode, int $value, int $codAmount): int
    {
        if ($codAmount <= 0) {
            throw new InvalidArgumentException('A deposit needs a cash-on-delivery amount.');
        }
        $amount = match ($mode) {
            'fixed' => $value,
            'percent' => (int) (ceil($codAmount * max(1, min(100, $value)) / 100 / 100) * 100),
        };

        return max(1, min($codAmount, $amount));
    }
}
