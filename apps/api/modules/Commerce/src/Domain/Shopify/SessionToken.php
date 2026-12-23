<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain\Shopify;

/**
 * A Shopify session token (`id_token` on the app URL): a JWT, HS256, signed with the app's client secret.
 *
 * Shopify's claims: `iss` "https://<shop>/admin", `dest` "https://<shop>", `aud` the app's client id, `exp` / `nbf` /
 * `iat` (it lives one minute), `sub` (the staff member), `jti`, `sid`. verify() checks all of it: the header (HS256 only,
 * never `none`), the signature against any of the given secrets (current first, then the previous one while rotating),
 * the audience, the time window with a small leeway for clock skew, and that `dest` is exactly the shop the query names
 * and `iss` is that shop's admin. Any failure throws InvalidSessionToken with the reason the browser is sent back with.
 */
final readonly class SessionToken
{
    /** Seconds of clock skew allowed on exp and nbf. */
    public const LEEWAY = 10;

    /** @param array<string, mixed> $claims */
    private function __construct(public array $claims) {}

    /**
     * @param  list<string>  $secrets
     *
     * @throws InvalidSessionToken invalid-signature (malformed, wrong algorithm, signature or audience), expired, shop-mismatch
     */
    public static function verify(string $jwt, array $secrets, string $clientId, ShopDomain $shop, int $now, int $leeway = self::LEEWAY): self
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || strlen($jwt) > 4096) {
            throw new InvalidSessionToken('invalid-signature');
        }
        [$head, $body, $signature] = $parts;

        $header = self::decodeJson($head);
        if ($header === null || ($header['alg'] ?? null) !== 'HS256' || (isset($header['typ']) && $header['typ'] !== 'JWT')) {
            throw new InvalidSessionToken('invalid-signature');
        }

        $given = self::base64UrlDecode($signature);
        $signed = false;
        foreach ($secrets as $secret) {
            if ($secret !== '' && $given !== null && hash_equals(hash_hmac('sha256', $head.'.'.$body, $secret, true), $given)) {
                $signed = true;
                break;
            }
        }
        if (! $signed) {
            throw new InvalidSessionToken('invalid-signature');
        }

        $claims = self::decodeJson($body);
        if ($claims === null) {
            throw new InvalidSessionToken('invalid-signature');
        }

        // aud may be a string or a list of strings (RFC 7519); Shopify sends the client id
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if ($clientId === '' || ! in_array($clientId, array_filter($audiences, 'is_string'), true)) {
            throw new InvalidSessionToken('invalid-signature');
        }

        $exp = $claims['exp'] ?? null;
        $nbf = $claims['nbf'] ?? null;
        if (! is_int($exp) || $exp + $leeway < $now) {
            throw new InvalidSessionToken('expired');
        }
        if ($nbf !== null && (! is_int($nbf) || $nbf - $leeway > $now)) {
            throw new InvalidSessionToken('expired');
        }

        $dest = $claims['dest'] ?? null;
        $iss = $claims['iss'] ?? null;
        if (! is_string($dest) || ! hash_equals('https://'.$shop->value, strtolower($dest))) {
            throw new InvalidSessionToken('shop-mismatch');
        }
        if (! is_string($iss) || ! hash_equals('https://'.$shop->value.'/admin', strtolower($iss))) {
            throw new InvalidSessionToken('shop-mismatch');
        }

        return new self($claims);
    }

    /** @return array<string, mixed>|null */
    private static function decodeJson(string $segment): ?array
    {
        $raw = self::base64UrlDecode($segment);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true, 8);

        return is_array($decoded) && ! array_is_list($decoded) ? $decoded : null;
    }

    private static function base64UrlDecode(string $segment): ?string
    {
        if ($segment === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $segment) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
