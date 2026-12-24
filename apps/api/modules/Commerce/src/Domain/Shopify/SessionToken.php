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
    public static function verify(#[\SensitiveParameter] string $jwt, #[\SensitiveParameter] array $secrets, string $clientId, ShopDomain $shop, int $now, int $leeway = self::LEEWAY): self
    {
        $claims = self::signed($jwt, $secrets, $clientId, $now, $leeway);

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

    /**
     * A checkout extension's token (the thank-you page): the same signature, audience and time, but it speaks for a
     * shopper, not for staff. `dest` is the shop without a scheme. What tells the two apart is Shopify's own rule: an `iss` that
     * ends with "/admin" is the admin's, so it is refused here, and any other (or none) by verify(). It proves the shop and
     * nothing about an order. https://shopify.dev/docs/api/checkout-ui-extensions/latest/target-apis/platform-apis/session-token-api
     *
     * @param  list<string>  $secrets
     *
     * @throws InvalidSessionToken
     */
    public static function verifyCheckout(#[\SensitiveParameter] string $jwt, #[\SensitiveParameter] array $secrets, string $clientId, ShopDomain $shop, int $now, int $leeway = self::LEEWAY): self
    {
        $claims = self::signed($jwt, $secrets, $clientId, $now, $leeway);
        $dest = $claims['dest'] ?? null;
        if (self::fromAdmin($claims) || ! is_string($dest) || ! hash_equals($shop->value, (string) preg_replace('#\Ahttps://#', '', strtolower($dest)))) {
            throw new InvalidSessionToken('shop-mismatch');
        }

        return new self($claims);
    }

    /**
     * What a token says before anything is checked: only to pick the app (`aud`) and the shop (`dest`) it must then be
     * verified against.
     *
     * @return array{client_id: string, dest: string, admin: bool}|null
     */
    public static function claimed(#[\SensitiveParameter] string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        $claims = count($parts) === 3 && strlen($jwt) <= 4096 ? self::decodeJson($parts[1]) : null;
        $aud = $claims['aud'] ?? null;
        $dest = $claims['dest'] ?? null;
        if ($claims === null || ! is_string($aud) || ! is_string($dest)) {
            return null;
        }

        return ['client_id' => $aud, 'dest' => (string) preg_replace('#\Ahttps://#', '', strtolower($dest)), 'admin' => self::fromAdmin($claims)];
    }

    /** @param array<string, mixed> $claims */
    private static function fromAdmin(array $claims): bool
    {
        $iss = $claims['iss'] ?? null;

        return $iss !== null && (! is_string($iss) || str_ends_with(strtolower($iss), '/admin'));
    }

    /**
     * The claims of a token whose header, signature, audience and time window check out.
     *
     * @param  list<string>  $secrets
     * @return array<string, mixed>
     *
     * @throws InvalidSessionToken invalid-signature, expired
     */
    private static function signed(#[\SensitiveParameter] string $jwt, #[\SensitiveParameter] array $secrets, string $clientId, int $now, int $leeway): array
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

        return $claims;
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
