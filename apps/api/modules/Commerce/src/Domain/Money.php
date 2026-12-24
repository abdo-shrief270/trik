<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain;

use InvalidArgumentException;
use Modules\Addresses\Domain\Currency;

/** Store amounts ("450.00", "1250.5", 99) to minor units (piastres; fils of a dinar, three digits), without float rounding errors. */
final class Money
{
    public static function minor(string|int|float|null $amount, string $currency = 'EGP'): int
    {
        $digits = Currency::minorDigits($currency);
        $unit = 10 ** $digits;
        if ($amount === null || $amount === '') {
            return 0;
        }
        if (is_int($amount)) {
            return $amount * $unit;
        }

        $s = is_float($amount) ? sprintf('%.6F', $amount) : trim($amount);

        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $s, $m) !== 1) {
            throw new InvalidArgumentException("Not an amount: {$s}");
        }

        $frac = str_pad($m[3] ?? '', $digits + 1, '0');
        $minor = (int) $m[2] * $unit + (int) substr($frac, 0, $digits);
        if ((int) $frac[$digits] >= 5) {
            $minor++; // half up on the first decimal the currency doesn't have
        }

        return $m[1] === '-' ? -$minor : $minor;
    }
}
