<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

use RuntimeException;

/**
 * The stored form of a "do not message" tombstone's number (`contacts_optout_tombstones.phone_hash`, 64 hex
 * characters): a digest of the workspace and the number, sealed with the tombstone key.
 *
 *  - The digest: the first 24 bytes of SHA-256("optout|<workspace>|<digits>"), then 8 check bytes of the workspace
 *    (SHA-256("optout-check|<workspace>")): 32 bytes, two AES blocks.
 *  - The seal: AES-256-CBC with a fixed IV and no padding, under a key derived from the secret (HMAC-SHA256 of a fixed
 *    label, so the configured secret itself never keys anything stored). Deterministic on purpose: the same number in
 *    the same workspace must give the same token, so a lookup is one indexed `in`. The input is itself a hash, so equal
 *    tokens tell nothing beyond "the same number in the same workspace", which is what the lookup needs.
 *  - Without the key a token is unreadable and unguessable; with it, as with a keyed hash, a number can only be found
 *    by trying numbers.
 *  - Unlike a keyed hash, a token can move to another key without the number (open(), then seal it again), so a key
 *    rotation rewrites every tombstone (`trik:tombstones:rekey`). open() refuses a token sealed with another key (the
 *    check bytes don't match: 1 in 2^64 passes).
 *
 * Tombstones written before the dedicated key (#588) are HMAC-SHA256 under a secret derived from APP_KEY: legacy(),
 * matched only through the documented fallback (OptOutTombstones, `contacts.tombstones.legacy_app_key`).
 */
final class TombstoneToken
{
    private const string CIPHER = 'aes-256-cbc';

    private const string LABEL = 'trik:contacts:optout-tombstone:v2';

    private const string LEGACY_LABEL = 'trik:contacts:optout-tombstone:v1';

    /** The AES key for a configured secret (raw bytes, at least 32). */
    public static function key(string $secret): string
    {
        return hash_hmac('sha256', self::LABEL, $secret, true);
    }

    /** The token of a number in a workspace under a key (from key()). */
    public static function seal(string $workspaceId, string $digits, string $key): string
    {
        return self::encrypt(substr(hash('sha256', 'optout|'.$workspaceId.'|'.$digits, true), 0, 24).self::check($workspaceId), $key);
    }

    /**
     * The sealed digest of a token, or null when this key didn't seal it (for this workspace) or it isn't a token.
     */
    public static function open(string $workspaceId, string $token, string $key): ?string
    {
        if (strlen($key) !== 32 || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        $plain = openssl_decrypt((string) hex2bin($token), self::CIPHER, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
        if ($plain === false || strlen($plain) !== 32 || ! hash_equals(self::check($workspaceId), substr($plain, 24))) {
            return null;
        }

        return $plain;
    }

    /** A token sealed with $from, sealed again with $to; null when $from didn't seal it. */
    public static function reseal(string $workspaceId, string $token, string $from, string $to): ?string
    {
        $plain = self::open($workspaceId, $token, $from);

        return $plain === null ? null : self::encrypt($plain, $to);
    }

    /** The HMAC secret of a tombstone written before the dedicated key, for an app key (APP_KEY's config string). */
    public static function legacySecret(string $appKey): string
    {
        return hash_hmac('sha256', self::LEGACY_LABEL, $appKey, true);
    }

    /** A tombstone written before the dedicated key: HMAC-SHA256 of the workspace and the number. */
    public static function legacy(string $workspaceId, string $digits, string $legacySecret): string
    {
        return hash_hmac('sha256', 'optout|'.$workspaceId.'|'.$digits, $legacySecret);
    }

    private static function encrypt(string $plain, string $key): string
    {
        $sealed = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
        if ($sealed === false || strlen($sealed) !== 32) {
            throw new RuntimeException('Tombstone token could not be sealed.');
        }

        return bin2hex($sealed);
    }

    private static function check(string $workspaceId): string
    {
        return substr(hash('sha256', 'optout-check|'.$workspaceId, true), 0, 8);
    }
}
