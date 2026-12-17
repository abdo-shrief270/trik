<?php

declare(strict_types=1);

namespace App\Support\Webhooks;

/**
 * The signature on every webhook Trik sends (store webhooks #121, developer webhooks #285):
 * `Trik-Signature: v1=<hex HMAC-SHA256(secret, "<Trik-Webhook-Timestamp>.<raw body>")>`. Receivers check it with the
 * constant-time comparison below, refuse timestamps more than 5 minutes away (a replayed request), and de-duplicate on
 * `Trik-Webhook-Id` (the same on retries and replays).
 */
final class WebhookSignature
{
    public const int TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** What a receiver does (the guides show the same in JS and PHP); used by Trik's own tests. */
    public static function verify(string $secret, string $header, string $timestamp, string $body, ?int $now = null): bool
    {
        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1 || abs(($now ?? now()->getTimestamp()) - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            if (hash_equals(self::sign($secret, (int) $timestamp, $body), trim($candidate))) {
                return true;
            }
        }

        return false;
    }
}
