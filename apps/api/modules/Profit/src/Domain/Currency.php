<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * Currencies and conversion with a stored rate. A rate is in micros: 1 unit of the source currency =
 * rate_micros / 1,000,000 units of the target. Amounts are minor units of each currency (ISO 4217 digits), so
 * 10.000 KWD and 10.00 USD convert correctly. Integer arithmetic only (bcmath for the intermediate product), rounded
 * half away from zero to the target's minor unit, once per amount (a sum is converted row by row, then added).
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

    /**
     * Minor units of $from to minor units of $to at the rate (micros), exactly: amount × rate × 10^digits(to) ÷
     * (10^digits(from) × 1,000,000) in integer arithmetic (no float drift), rounded half away from zero.
     */
    public static function convert(int $amount, string $from, string $to, int $rateMicros): int
    {
        if (strtoupper($from) === strtoupper($to)) {
            return $amount;
        }

        return self::mulDiv($amount, $rateMicros * 10 ** self::digits($to), 10 ** self::digits($from) * 1_000_000);
    }

    /**
     * round($a × $b ÷ $den), half away from zero, exact for any int inputs (bcmath; the product may exceed 64 bits).
     * A result beyond the int range is clamped to it.
     */
    public static function mulDiv(int $a, int $b, int $den): int
    {
        if ($den <= 0) {
            throw new \InvalidArgumentException('The divisor must be positive.');
        }
        $product = bcmul((string) $a, (string) $b, 0);
        $quotient = bcdiv($product, (string) $den, 0); // truncated toward zero
        $twiceRest = bcmul(bcsub($product, bcmul($quotient, (string) $den, 0), 0), '2', 0);
        if (bccomp(ltrim($twiceRest, '-'), (string) $den, 0) >= 0) {
            $quotient = bcadd($quotient, str_starts_with($product, '-') ? '-1' : '1', 0);
        }
        if (bccomp($quotient, (string) PHP_INT_MAX, 0) > 0) {
            return PHP_INT_MAX;
        }
        if (bccomp($quotient, (string) PHP_INT_MIN, 0) < 0) {
            return PHP_INT_MIN;
        }

        return (int) $quotient;
    }

    /**
     * A decimal number as an API sends it ("12.345", 12.3, "1e2") scaled by 10^$scale and rounded half away from zero,
     * without going through a float when it is a plain decimal string. Null when it isn't a number.
     */
    public static function scaleDecimal(mixed $value, int $scale): ?int
    {
        if (is_int($value)) {
            return $scale >= 0 ? self::mulDiv($value, 10 ** $scale, 1) : self::mulDiv($value, 1, 10 ** -$scale);
        }
        $text = is_float($value) ? sprintf('%.6F', $value) : (is_string($value) ? trim($value) : null);
        if ($text === null || preg_match('/^(-?)(\d{1,13})(?:\.(\d{1,6}))?$/', $text, $m) !== 1) {
            return is_numeric($value) ? (int) round((float) $value * 10 ** $scale, 0, PHP_ROUND_HALF_UP) : null;
        }
        $fraction = $m[3] ?? '';
        $digits = strlen($fraction);
        $int = (int) ($m[1].$m[2].$fraction); // the number × 10^digits
        $shift = $scale - $digits;

        return $shift >= 0 ? self::mulDiv($int, 10 ** $shift, 1) : self::mulDiv($int, 1, 10 ** -$shift);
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
