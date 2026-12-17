<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/**
 * The national form of a stored phone (digits), for duplicate detection (#273): one customer saved as `201012345678`
 * by WhatsApp, `01012345678` by an old import and `1012345678` without its trunk zero all give `1012345678`. Only the
 * workspace's default country code is folded (`20` for Egypt); `00` before it too. Other numbers stay as they are.
 */
final class PhoneKey
{
    public static function of(string $digits, string $countryCode): string
    {
        $digits = preg_replace('/\D+/', '', $digits) ?? '';
        $cc = preg_replace('/\D+/', '', $countryCode) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if ($cc !== '' && str_starts_with($digits, $cc) && strlen($digits) - strlen($cc) >= 8 && $digits[strlen($cc)] !== '0') {
            return substr($digits, strlen($cc));
        }
        if (str_starts_with($digits, '0') && strlen($digits) >= 9 && $digits[1] !== '0') {
            return substr($digits, 1);
        }

        return $digits;
    }

    /**
     * The ways a national number can be stored: with the country code, with the trunk zero, bare.
     *
     * @return list<string>
     */
    public static function variants(string $digits, string $countryCode): array
    {
        $key = self::of($digits, $countryCode);
        $cc = preg_replace('/\D+/', '', $countryCode) ?? '';

        return array_values(array_unique([$key, $cc.$key, '0'.$key, '00'.$cc.$key, $digits]));
    }
}
