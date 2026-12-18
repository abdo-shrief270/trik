<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * Currencies and conversion with a stored rate. A rate is in micros: 1 unit of the source currency =
 * rate_micros / 1,000,000 units of the target. Amounts are minor units of each currency (ISO 4217 digits), so
 * 10.000 KWD and 10.00 USD convert correctly. Rounded half away from zero to the target's minor unit.
 */
final class Currency
{
    /** ISO 4217 currencies whose minor unit is not 2 digits (the ones sellers in the region meet). */
    private const array DIGITS = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'JPY' => 0, 'KRW' => 0, 'VND' => 0, 'CLP' => 0, 'ISK' => 0, 'XAF' => 0, 'XOF' => 0,
    ];

    public static function digits(string $currency): int
    {
        return self::DIGITS[strtoupper($currency)] ?? 2;
    }

    public static function valid(string $currency): bool
    {
        return preg_match('/^[A-Z]{3}$/', $currency) === 1;
    }

    /** Minor units of $from to minor units of $to at the rate (micros). */
    public static function convert(int $amount, string $from, string $to, int $rateMicros): int
    {
        if (strtoupper($from) === strtoupper($to)) {
            return $amount;
        }
        $major = $amount / (10 ** self::digits($from));
        $value = $major * ($rateMicros / 1_000_000) * (10 ** self::digits($to));

        return (int) round($value, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * A decimal amount as typed or exported ("1,250.50", "١٢٥٠٫٥", "1250") in the minor unit of the currency, or null
     * when it isn't a non-negative amount with at most the currency's digits.
     */
    public static function parse(string $text, string $currency): ?int
    {
        $t = strtr(trim($text), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => ',', ' ' => '', "\u{00A0}" => '']);
        $t = (string) preg_replace('/^(EGP|USD|SAR|AED|KWD|ج\.?م\.?|\$)|(EGP|USD|SAR|AED|KWD|ج\.?م\.?|\$)$/u', '', $t);
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $t) === 1) {
            $t = str_replace(',', '', $t);
        }
        $digits = self::digits($currency);
        if (preg_match('/^(\d{1,13})(?:\.(\d+))?$/', $t, $m) !== 1) {
            return null;
        }
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > $digits) {
            return null;
        }

        return (int) $m[1] * (10 ** $digits) + ($digits === 0 ? 0 : (int) str_pad($fraction, $digits, '0'));
    }

    /** A decimal rate ("50.25") in micros, or null. */
    public static function rateMicros(string $text): ?int
    {
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,6}))?$/', trim($text), $m) !== 1) {
            return null;
        }
        $micros = (int) $m[1] * 1_000_000 + (int) str_pad($m[2] ?? '', 6, '0');

        return $micros > 0 ? $micros : null;
    }
}
