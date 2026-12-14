<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/** Integer money (piastres): no float ever touches an amount. */
final class Money
{
    /** $amount × $part ÷ $whole, rounded down (a proration never charges a piastre more than the time left). */
    public static function prorate(int $amount, int $part, int $whole): int
    {
        if ($whole <= 0 || $part <= 0 || $amount <= 0) {
            return 0;
        }

        return intdiv($amount * min($part, $whole), $whole);
    }

    /** $amount × $basisPoints ÷ 10,000, rounded half up (VAT: 1400 = 14%). */
    public static function basisPoints(int $amount, int $basisPoints): int
    {
        if ($amount <= 0 || $basisPoints <= 0) {
            return 0;
        }

        return intdiv($amount * $basisPoints + 5_000, 10_000);
    }

    /** "1,499.00 EGP" (for invoices and emails; the apps format amounts themselves). */
    public static function format(int $amount, string $currency): string
    {
        $sign = $amount < 0 ? '-' : '';
        $abs = abs($amount);

        return $sign.number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT).' '.$currency;
    }
}
