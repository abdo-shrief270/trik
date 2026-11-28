<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies the Cloudflare Access JWT on admin requests (ADR 0013 §3): only people Cloudflare let through reach the
 * admin API, even with a valid Trik token. RS256 against the team's published keys (cached an hour, refreshed once
 * for an unknown key id), audience = the application's AUD tag, issuer = the team domain, not expired.
 *
 * `trik.platform.access.required` is true in production; there, missing configuration fails closed.
 */
final class CloudflareAccess
{
    public const string HEADER = 'Cf-Access-Jwt-Assertion';

    /** @return array{email: string|null}|null the verified claims, or null when access is refused */
    public function verify(Request $request): ?array
    {
        if (! (bool) config('trik.platform.access.required')) {
            return ['email' => null];
        }

        $team = (string) config('trik.platform.access.team_domain');
        $aud = (string) config('trik.platform.access.aud');
        $jwt = (string) ($request->header(self::HEADER) ?? '');

        if ($team === '' || $aud === '' || substr_count($jwt, '.') !== 2) {
            return null;
        }

        [$h, $p, $s] = explode('.', $jwt);
        $header = json_decode(self::b64($h), true);
        $claims = json_decode(self::b64($p), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? '') !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            return null;
        }

        $pem = $this->key($team, $header['kid']);
        if ($pem === null || openssl_verify("{$h}.{$p}", self::b64($s), $pem, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        $now = time();
        $audiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        $valid = in_array($aud, $audiences, true)
            && ($claims['iss'] ?? null) === "https://{$team}"
            && is_int($claims['exp'] ?? null) && $claims['exp'] > $now - 30
            && (! isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf'] <= $now + 30));

        return $valid ? ['email' => is_string($claims['email'] ?? null) ? mb_strtolower($claims['email']) : null] : null;
    }

    private function key(string $team, string $kid): ?string
    {
        foreach ([false, true] as $refresh) {
            $cacheKey = "platform:cf-access-certs:{$team}";
            if ($refresh) {
                Cache::forget($cacheKey);
            }
            /** @var array<string, string> $keys */
            $keys = Cache::remember($cacheKey, 3600, function () use ($team): array {
                $res = Http::timeout(5)->get("https://{$team}/cdn-cgi/access/certs");
                $out = [];
                foreach ((array) $res->json('keys', []) as $jwk) {
                    if (is_array($jwk) && ($jwk['kty'] ?? '') === 'RSA' && is_string($jwk['kid'] ?? null) && is_string($jwk['n'] ?? null) && is_string($jwk['e'] ?? null)) {
                        $out[$jwk['kid']] = self::pem($jwk['n'], $jwk['e']);
                    }
                }

                return $out;
            });
            if (isset($keys[$kid])) {
                return $keys[$kid];
            }
        }

        return null;
    }

    /** An RSA public key (JWK n, e) as PEM: SubjectPublicKeyInfo { rsaEncryption, RSAPublicKey { n, e } }. */
    public static function pem(string $n, string $e): string
    {
        $int = fn (string $bytes): string => "\x02".self::len(($bytes = (ord($bytes[0]) > 0x7F ? "\x00".$bytes : $bytes))).$bytes;
        $seq = fn (string $body): string => "\x30".self::len($body).$body;
        $rsaKey = $seq($int(self::b64($n)).$int(self::b64($e)));
        $algorithm = $seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $der = $seq($algorithm."\x03".self::len("\x00".$rsaKey)."\x00".$rsaKey);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END PUBLIC KEY-----';
    }

    private static function len(string $body): string
    {
        $n = strlen($body);
        if ($n < 0x80) {
            return chr($n);
        }
        $bytes = ltrim(pack('N', $n), "\x00");

        return chr((0x80 | strlen($bytes)) & 0xFF).$bytes;
    }

    private static function b64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}
