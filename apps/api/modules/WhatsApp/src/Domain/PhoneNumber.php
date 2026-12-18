<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

use InvalidArgumentException;

/**
 * A phone number in international form, stored as digits only (WhatsApp's wa_id format).
 * Local numbers starting with 0 get the default country code: 01012345678 → 201012345678; with a Kuwaiti, Qatari,
 * Bahraini or Omani default, 8 bare digits get it too: 50012345 → 96550012345.
 * Arabic-Indic (٠١٢) and Persian (۰۱۲) digits are read as the same Western digits (#91), also mixed in one number.
 */
final readonly class PhoneNumber
{
    private const array DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '＋' => '+', // the full-width plus some keyboards type
    ];

    /** Calling codes whose local numbers are 8 digits without a trunk 0: Kuwait, Qatar, Bahrain, Oman (#296). */
    private const array EIGHT_DIGIT_LOCAL = ['965', '974', '973', '968'];

    private function __construct(public string $digits) {}

    public static function fromString(string $raw, string $defaultCountryCode = '20'): self
    {
        $digits = self::normalise($raw, $defaultCountryCode);

        if (preg_match('/^[1-9]\d{7,14}$/', $digits) !== 1) {
            throw new InvalidArgumentException("Not a valid phone number: {$raw}");
        }

        return new self($digits);
    }

    /**
     * What a person typed in a search box, as the start of stored digits (#91): `٠١٠١٢` → `201012`, `+20 10` → `2010`,
     * `0020 10` → `2010`. Null when fewer than $minDigits digits are left (too broad to search).
     */
    public static function searchPrefix(string $raw, string $defaultCountryCode = '20', int $minDigits = 4): ?string
    {
        $digits = self::normalise($raw, $defaultCountryCode);

        return strlen($digits) >= $minDigits && strlen($digits) <= 15 ? $digits : null;
    }

    /** Arabic-Indic and Persian digits (and a full-width plus) as Western ones; everything else is kept. */
    public static function westernDigits(string $text): string
    {
        return strtr($text, self::DIGITS);
    }

    public function e164(): string
    {
        return '+'.$this->digits;
    }

    public function equals(self $other): bool
    {
        return $this->digits === $other->digits;
    }

    /** Digits only, with the international prefix (+ or 00) or the default country code for a leading 0. */
    private static function normalise(string $raw, string $defaultCountryCode): string
    {
        // spaces, dashes, brackets and the invisible direction marks Arabic text carries all go
        $western = trim(self::westernDigits($raw));
        $trimmed = preg_replace('/^[^+\d]+/u', '', $western) ?? $western; // null: not valid UTF-8
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if (str_starts_with($trimmed, '+')) {
            return $digits;
        }
        if (str_starts_with($digits, '00')) {
            return substr($digits, 2);
        }
        if (str_starts_with($digits, '0')) {
            return $defaultCountryCode.substr($digits, 1);
        }
        // Kuwait, Qatar, Bahrain and Oman write local numbers as 8 digits without a trunk 0 (#296)
        if (strlen($digits) === 8 && in_array($defaultCountryCode, self::EIGHT_DIGIT_LOCAL, true)) {
            return $defaultCountryCode.$digits;
        }

        return $digits;
    }
}
