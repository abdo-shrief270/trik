<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Support\Http\Problem;

/**
 * Centrifugo connection tokens: a JWT (HS256) signed with CENTRIFUGO_TOKEN_HMAC_SECRET, naming the user and the
 * channels the server subscribes them to (server-side subscriptions: clients can't subscribe to anything else).
 * Short-lived; the client asks for a new one before it expires, so a person removed from a workspace drops off
 * at the next refresh.
 */
final class ConnectionToken
{
    public const int TTL_SECONDS = 600;

    /**
     * @param  list<string>  $channels
     * @return array{token: string, expires_at: int}
     */
    public static function issue(string $userId, array $channels): array
    {
        $secret = (string) config('services.centrifugo.token_secret');

        if (strlen($secret) < 32) {
            throw Problem::make(503, 'realtime-unavailable', 'Real-time updates are not configured.');
        }

        $now = time();
        $claims = ['sub' => $userId, 'iat' => $now, 'exp' => $now + self::TTL_SECONDS, 'channels' => array_values($channels)];

        $segments = [self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)), self::b64(json_encode($claims, JSON_THROW_ON_ERROR))];
        $segments[] = self::b64(hash_hmac('sha256', implode('.', $segments), $secret, true));

        return ['token' => implode('.', $segments), 'expires_at' => $claims['exp']];
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
