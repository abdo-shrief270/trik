<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Consent;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Binds a store consent flow (Google Sheets sign-in, WooCommerce's approval page, Shopify's install) to the browser that
 * started it (#564 review). The member's own request (the connect call, or Shopify's app URL) gets an HttpOnly, Secure,
 * SameSite=Lax cookie holding a random nonce, scoped to the path of the step that must see it and living as long as the
 * flow; only the nonce's SHA-256 is kept with the flow's state. The step that finishes the flow (the OAuth callback,
 * WooCommerce's return, the Shopify claim) refuses unless the same browser sends the matching cookie, so a consent link
 * forwarded to someone else, or opened in another browser, connects nothing.
 *
 * The cookies are never encrypted by Laravel (CommerceServiceProvider lists them in EncryptCookies' exceptions): the
 * callbacks run without the cookie middleware, and the value is a random nonce whose hash is all the server keeps.
 */
final class BrowserBinding
{
    public const SHOPIFY = 'shopify';

    public const SHOPIFY_CLAIM = 'shopify_claim';

    public const SHEETS = 'sheets';

    public const WOOCOMMERCE = 'woocommerce';

    /** flow => [cookie name, the path below the API's base that must see it] */
    private const FLOWS = [
        self::SHOPIFY => ['trik_consent_shopify', '/webhooks/shopify/oauth'],
        self::SHOPIFY_CLAIM => ['trik_consent_shopify_claim', '/v1/commerce/shopify/claim'],
        self::SHEETS => ['trik_consent_sheets', '/webhooks/google/oauth'],
        self::WOOCOMMERCE => ['trik_consent_woocommerce', '/webhooks/woocommerce/return'],
    ];

    /**
     * A new nonce for $flow: its hash (keep it with the flow's state) and the cookie that carries it.
     *
     * @return array{0: string, 1: Cookie}
     */
    public static function issue(string $flow, int $ttlSeconds): array
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [self::hash($nonce), self::cookie($flow, $nonce, now()->addSeconds($ttlSeconds)->getTimestamp())];
    }

    /** The nonce this browser sent for $flow, if any. */
    public static function nonce(Request $request, string $flow): ?string
    {
        $value = $request->cookies->get(self::name($flow));

        return is_string($value) && $value !== '' && strlen($value) <= 128 ? $value : null;
    }

    /** True when the browser's nonce is the one whose hash the flow kept. */
    public static function matches(mixed $storedHash, ?string $nonce): bool
    {
        return is_string($storedHash) && $storedHash !== '' && $nonce !== null && hash_equals($storedHash, self::hash($nonce));
    }

    /** Removes the flow's cookie from the browser (the flow is over, whatever the outcome). */
    public static function forget(string $flow): Cookie
    {
        return self::cookie($flow, '', 1);
    }

    public static function hash(string $nonce): string
    {
        return hash('sha256', $nonce);
    }

    /** @return list<string> */
    public static function cookieNames(): array
    {
        return array_values(array_map(fn (array $f): string => $f[0], self::FLOWS));
    }

    public static function name(string $flow): string
    {
        return self::FLOWS[$flow][0] ?? throw new InvalidArgumentException("Unknown consent flow {$flow}.");
    }

    private static function cookie(string $flow, string $value, int $expires): Cookie
    {
        // Host-only (no Domain): the cookie goes back to the API's own host only. The API may live under a path.
        $base = rtrim((string) parse_url(ShopifyInstall::publicUrl(), PHP_URL_PATH), '/');

        return Cookie::create(self::name($flow), $value, $expires, $base.self::FLOWS[$flow][1], null, true, true, false, Cookie::SAMESITE_LAX);
    }
}
