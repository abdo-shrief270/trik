<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * Public codes: lowercase Crockford base32 (no i, l, o, u), random. A chat link's code is 10 characters (50 bits: a
 * guess hits one of a million links once in a billion tries, and the public routes are rate limited per IP); the
 * website button's key is 16.
 */
final class LinkCode
{
    public const string ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    public const int LENGTH = 10;

    public const string PATTERN = '[0-9a-hjkmnp-tv-z]';

    public static function make(int $length = self::LENGTH): string
    {
        $code = '';
        foreach (str_split(random_bytes(max(1, $length))) as $byte) {
            $code .= self::ALPHABET[ord($byte) & 31];
        }

        return $code;
    }

    public static function valid(string $code, int $length = self::LENGTH): bool
    {
        return preg_match('/^'.self::PATTERN.'{'.$length.'}$/', $code) === 1;
    }
}
