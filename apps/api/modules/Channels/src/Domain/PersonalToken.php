<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * A campaign recipient's token in their personal link (#128): their phone, encrypted with the link's own key (one
 * AES block: 8 bytes of phone digits as an integer, 8 bytes that must match the key's check), 22 characters. Nothing is
 * stored per recipient; a click decrypts it back to the phone, finds the contact and keeps only the contact id. A
 * forged or damaged token decrypts to garbage and is refused (1 in 2^64 passes).
 */
final class PersonalToken
{
    public const int LENGTH = 22;

    private const string CIPHER = 'aes-128-ecb';

    public static function make(string $secret, string $phoneDigits): ?string
    {
        if (preg_match('/^[0-9]{6,15}$/', $phoneDigits) !== 1 || strlen($secret) !== 16) {
            return null;
        }
        $block = pack('J', (int) $phoneDigits).self::check($secret);
        $sealed = openssl_encrypt($block, self::CIPHER, $secret, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);

        return $sealed === false ? null : rtrim(strtr(base64_encode($sealed), '+/', '-_'), '=');
    }

    /** The phone digits, or null for a token this key never made. */
    public static function read(string $secret, string $token): ?string
    {
        if (strlen($token) !== self::LENGTH || preg_match('/^[A-Za-z0-9_-]+$/', $token) !== 1 || strlen($secret) !== 16) {
            return null;
        }
        $sealed = base64_decode(strtr($token, '-_', '+/').'==', true);
        if ($sealed === false || strlen($sealed) !== 16) {
            return null;
        }
        $block = openssl_decrypt($sealed, self::CIPHER, $secret, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($block === false || strlen($block) !== 16 || ! hash_equals(self::check($secret), substr($block, 8))) {
            return null;
        }
        /** @var array{1: int} $n */
        $n = unpack('J', substr($block, 0, 8));

        return $n[1] > 0 ? (string) $n[1] : null;
    }

    private static function check(string $secret): string
    {
        return substr(hash('sha256', 'trik-personal-link|'.$secret, true), 0, 8);
    }
}
