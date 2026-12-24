<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * Minor units per currency (ISO 4217): amounts in Trik are integers in the currency's minor unit, so 950 EGP is 95000
 * piastres, 49.50 SAR is 4950 halalas, 12 AED is 1200 fils, and 1.250 KWD is 1250 fils (three digits).
 */
final class Currency
{
    private const array THREE_DIGITS = ['KWD', 'BHD', 'OMR', 'JOD', 'TND', 'LYD', 'IQD'];

    public static function minorDigits(string $currency): int
    {
        return in_array(strtoupper(trim($currency)), self::THREE_DIGITS, true) ? 3 : 2;
    }

    /** The amount in major units with all its decimals and no separators, for files and sheets: (95000, EGP) → "950.00", (12345, KWD) → "12.345". */
    public static function plain(int $minor, string $currency): string
    {
        $digits = self::minorDigits($currency);

        return number_format($minor / 10 ** $digits, $digits, '.', '');
    }

    /** The amount in major units, as text with Western digits: (4950, SAR) → "49.50"; whole amounts without decimals. */
    public static function major(int $minor, string $currency): string
    {
        $digits = self::minorDigits($currency);
        $factor = 10 ** $digits;

        return number_format($minor / $factor, $minor % $factor === 0 ? 0 : $digits, '.', ',');
    }
}
