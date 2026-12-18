<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * A website chat visitor's token (#275): which widget and which visitor, until when, signed (HMAC-SHA256) with a key
 * derived from the app key. Nothing is stored for a visitor until their first message, so opening the widget costs no
 * write; the token can't be moved to another widget or visitor, or extended, without the key.
 *
 *     wv1.<base64url(widget id | visitor id | expires)>.<base64url(hmac)>
 */
final class VisitorToken
{
    private const string PREFIX = 'wv1';

    public static function issue(string $secret, string $widgetId, string $visitorId, int $expiresAt): string
    {
        $payload = self::b64($widgetId.'|'.$visitorId.'|'.$expiresAt);

        return self::PREFIX.'.'.$payload.'.'.self::b64(hash_hmac('sha256', self::PREFIX.'.'.$payload, $secret, true));
    }

    /** @return array{widget_id: string, visitor_id: string, expires_at: int}|null null when forged, malformed or expired */
    public static function read(string $secret, string $token, int $now): ?array
    {
        if (strlen($token) > 300 || preg_match('/^wv1\.([A-Za-z0-9_-]{1,200})\.([A-Za-z0-9_-]{43})$/', $token, $m) !== 1) {
            return null;
        }
        if (! hash_equals(self::b64(hash_hmac('sha256', self::PREFIX.'.'.$m[1], $secret, true)), $m[2])) {
            return null;
        }
        $parts = explode('|', (string) base64_decode(strtr($m[1], '-_', '+/'), true));
        if (count($parts) !== 3 || ! ctype_digit($parts[2]) || (int) $parts[2] <= $now) {
            return null;
        }
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
        if (preg_match($uuid, $parts[0]) !== 1 || preg_match($uuid, $parts[1]) !== 1) {
            return null;
        }

        return ['widget_id' => $parts[0], 'visitor_id' => $parts[1], 'expires_at' => (int) $parts[2]];
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
