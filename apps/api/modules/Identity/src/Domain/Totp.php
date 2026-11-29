<?php

declare(strict_types=1);

namespace Modules\Identity\Domain;

/**
 * Time-based one-time passwords (RFC 6238 over RFC 4226): HMAC-SHA1, 6 digits, 30-second steps, what every
 * authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…) uses by default.
 */
final class Totp
{
    public const int DIGITS = 6;

    public const int PERIOD = 30;

    private const string BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new shared secret: 160 random bits, base32 (what apps expect). */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function step(int $unixTime): int
    {
        return intdiv($unixTime, self::PERIOD);
    }

    /** The code for one time step. */
    public static function code(string $secret, int $step, int $digits = self::DIGITS, string $algo = 'sha1'): string
    {
        $hash = hash_hmac($algo, pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The time step a code matches, within one step either side (clock drift), and only after `$lastUsedStep`: a code
     * that already signed someone in can't be used again. Null if it doesn't match.
     */
    public static function verify(string $secret, string $code, int $unixTime, ?int $lastUsedStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{'.self::DIGITS.'}$/', $code) !== 1) {
            return null;
        }

        $now = self::step($unixTime);
        $match = null;
        // check every candidate (constant work), keep the latest match
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code) && ($lastUsedStep === null || $step > $lastUsedStep)) {
                $match = $step;
            }
        }

        return $match;
    }

    /** The otpauth:// link an authenticator app reads from a QR code. */
    public static function uri(string $secret, string $account, string $issuer = 'Trik'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?'.http_build_query([
            'secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[\s=]/', '', $text));
        $bits = '';
        foreach (str_split($text) as $char) {
            $i = strpos(self::BASE32, $char);
            if ($i === false) {
                throw new \InvalidArgumentException('Not base32.');
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(((int) bindec($chunk)) & 0xFF);
            }
        }

        return $out;
    }
}
