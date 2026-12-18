<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/**
 * Numbers that can't be a customer's mobile (#198). No libphonenumber in Trik: the mobile plans of the first markets
 * (Egypt and the Gulf: Saudi Arabia, the UAE, Kuwait, Qatar, Bahrain, Oman), and for other country codes only the length E.164 allows. Digits only, with the
 * country code (WhatsApp's wa_id form).
 */
final class PhoneRules
{
    /** country code => the national mobile pattern (after the code) */
    private const array MOBILE = [
        '20' => '/^1[0125]\d{8}$/',          // Egypt: 010, 011, 012, 015 + 8 digits
        '966' => '/^5\d{8}$/',               // Saudi Arabia: 5X XXX XXXX
        '971' => '/^5[0-8]\d{7}$/',          // UAE: 50–58 + 7 digits
        '965' => '/^[4569]\d{7}$/',          // Kuwait: 4, 5, 6 or 9 + 7 digits
        '974' => '/^[3567]\d{7}$/',          // Qatar: 3, 5, 6 or 7 + 7 digits
        '973' => '/^(3\d|6[36])\d{6}$/',     // Bahrain: 3X, 63, 66 + 6 digits
        '968' => '/^[79]\d{7}$/',            // Oman: 7 or 9 + 7 digits
    ];

    public static function invalid(string $digits): bool
    {
        // not a number at all, or a run of one digit (01111111111): never a real customer
        if (preg_match('/^[1-9]\d{7,14}$/', $digits) !== 1 || preg_match('/^(\d)\1+$/', substr($digits, -8)) === 1) {
            return true;
        }
        foreach (self::MOBILE as $code => $pattern) {
            $code = (string) $code; // PHP keeps numeric keys as integers
            if (str_starts_with($digits, $code)) {
                return preg_match($pattern, substr($digits, strlen($code))) !== 1;
            }
        }

        return false; // other countries: only the shape above
    }
}
