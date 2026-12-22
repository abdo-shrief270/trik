<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use Modules\Contacts\Domain\TombstoneToken;

/**
 * The keys of the "do not message" tombstones (config `contacts.tombstones`, owner decision 2026-12-18), read from the
 * configuration on every call (nothing kept between requests under Octane). Never stored, never logged: only the
 * derived AES keys leave this class, and only to TombstoneToken.
 *
 *  - current(): TOMBSTONE_KEY. Empty in production → TombstoneKeyMissing (the writer refuses; `platform:watch` alerts
 *    through `secrets.tombstone_key`). Empty elsewhere → a default derived from APP_KEY (dev, tests, CI). `base64:`
 *    followed by invalid base64, or shorter than 32 bytes, anywhere → TombstoneKeyMissing (each with its own message).
 *  - previous(): TOMBSTONE_PREVIOUS_KEYS, newest first; an unusable entry is skipped (and counted by status()).
 *  - legacy(): the APP_KEY-derived secrets of tombstones written before the dedicated key (#588), while
 *    `legacy_app_key` is on: APP_KEY and APP_PREVIOUS_KEYS, as #588 derived them.
 */
final class TombstoneKeys
{
    public const int MIN_BYTES = 32;

    private const string DEV_LABEL = 'trik:contacts:optout-tombstone:dev-default';

    /** decode()'s answer for `base64:` followed by something that isn't base64 (never a secret: it has a NUL byte). */
    private const string NOT_BASE64 = "\0not-base64";

    /**
     * The AES key new tombstones are sealed with.
     *
     * @throws TombstoneKeyMissing
     */
    public static function current(): string
    {
        $configured = (string) config('contacts.tombstones.key', '');
        if ($configured === '') {
            if (app()->isProduction()) {
                throw TombstoneKeyMissing::unset();
            }

            // dev, tests, CI: a stable default, never a constant (a non-production database may still hold real numbers)
            return TombstoneToken::key(hash_hmac('sha256', self::DEV_LABEL, (string) config('app.key'), true));
        }
        $secret = self::decode($configured);
        if ($secret === self::NOT_BASE64) {
            throw TombstoneKeyMissing::notBase64();
        }
        if ($secret === null) {
            throw TombstoneKeyMissing::tooShort();
        }

        return TombstoneToken::key($secret);
    }

    /** current(), or null when there is none (a lookup still matches what the other keys sealed). */
    public static function currentOrNull(): ?string
    {
        try {
            return self::current();
        } catch (TombstoneKeyMissing) {
            return null;
        }
    }

    /**
     * The AES keys of TOMBSTONE_PREVIOUS_KEYS, newest first, without the current one.
     *
     * @return list<string>
     */
    public static function previous(): array
    {
        $current = self::currentOrNull();
        $out = [];
        foreach (self::previousSecrets() as $secret) {
            if ($secret !== null) {
                $key = TombstoneToken::key($secret);
                if ($key !== $current && ! in_array($key, $out, true)) {
                    $out[] = $key;
                }
            }
        }

        return $out;
    }

    /**
     * The HMAC secrets of tombstones written before the dedicated key, while the fallback is on: one per app key
     * (APP_KEY, then APP_PREVIOUS_KEYS).
     *
     * @return list<string>
     */
    public static function legacy(): array
    {
        if (! (bool) config('contacts.tombstones.legacy_app_key', true)) {
            return [];
        }
        $keys = [(string) config('app.key')];
        foreach ((array) config('app.previous_keys', []) as $previous) {
            if (is_string($previous) && $previous !== '') {
                $keys[] = $previous;
            }
        }

        return array_values(array_map(TombstoneToken::legacySecret(...), array_values(array_unique(array_filter($keys, fn (string $k): bool => $k !== '')))));
    }

    /**
     * For `platform:watch` and the runbook: names and counts only.
     *
     * `key_error`: why a configured TOMBSTONE_KEY can't be used (`not-base64`, `too-short`), else null.
     *
     * @return array{key_set: bool, key_usable: bool, key_error: 'not-base64'|'too-short'|null, required: bool, previous: int, previous_invalid: int, legacy_fallback: bool}
     */
    public static function status(): array
    {
        $configured = (string) config('contacts.tombstones.key', '');
        $invalid = count(array_filter(self::previousSecrets(), fn (?string $s): bool => $s === null));
        $decoded = $configured === '' ? '' : self::decode($configured);

        return [
            'key_set' => $configured !== '',
            'key_error' => match (true) {
                $decoded === self::NOT_BASE64 => 'not-base64',
                $decoded === null => 'too-short',
                default => null,
            },
            'key_usable' => self::currentOrNull() !== null,
            'required' => app()->isProduction(),
            'previous' => count(self::previousSecrets()) - $invalid,
            'previous_invalid' => $invalid,
            'legacy_fallback' => (bool) config('contacts.tombstones.legacy_app_key', true),
        ];
    }

    /** @return list<string|null> each configured previous secret, decoded; null for one that can't be used */
    private static function previousSecrets(): array
    {
        $out = [];
        foreach ((array) config('contacts.tombstones.previous_keys', []) as $previous) {
            if (is_string($previous) && trim($previous) !== '') {
                $secret = self::decode(trim($previous));
                $out[] = $secret === self::NOT_BASE64 ? null : $secret;
            }
        }

        return $out;
    }

    /** The secret's bytes (`base64:` decoded); NOT_BASE64 when the part after `base64:` isn't base64; null when shorter than MIN_BYTES. */
    private static function decode(string $configured): ?string
    {
        if (str_starts_with($configured, 'base64:')) {
            $secret = base64_decode(substr($configured, 7), true);
            if ($secret === false) {
                return self::NOT_BASE64;
            }
        } else {
            $secret = $configured;
        }

        return strlen($secret) >= self::MIN_BYTES ? $secret : null;
    }
}
