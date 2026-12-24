<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use Modules\Commerce\Domain\Money;
use Modules\WhatsApp\Domain\PhoneNumber;

/** Small, forgiving readers for store payloads (every connector's mapper uses them). */
final class Fields
{
    public static function str(mixed $v, int $max = 255): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (! is_string($v) || trim($v) === '') {
            return null;
        }

        return mb_substr(trim($v), 0, $max);
    }

    public static function money(mixed $amount, string $currency = 'EGP'): ?int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }
        try {
            return max(0, Money::minor($amount, $currency));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function int(mixed $v): ?int
    {
        return is_int($v) ? $v : (is_string($v) && preg_match('/^-?\d{1,9}$/', $v) === 1 ? (int) $v : null);
    }

    public static function date(mixed $v): ?DateTimeImmutable
    {
        if (! is_string($v) || $v === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($v);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * The first usable phone, in international digits.
     *
     * @param  list<mixed>  $candidates
     */
    public static function phone(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (! is_string($c) || trim($c) === '') {
                continue;
            }
            try {
                return PhoneNumber::fromString($c)->digits;
            } catch (InvalidArgumentException) {
                // the next one
            }
        }

        return null;
    }

    public static function url(mixed $v): ?string
    {
        $s = self::str($v, 1000);

        return $s !== null && preg_match('#^https?://#i', $s) === 1 ? $s : null;
    }

    /** @return array<string, mixed> */
    public static function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    /** @return list<array<string, mixed>> */
    public static function list(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }
}
