<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Commerce\Domain\Shopify\InvalidSessionToken;
use Modules\Commerce\Domain\Shopify\SessionToken;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;

/**
 * Who sent a Shopify token, checked in full on every request: the embedded app it was made for, the shop, and the staff
 * member (`sub`), or a shopper of that shop for a checkout token ($userId null). Nothing is kept between requests: Shopify's
 * tokens live a minute (five at checkout) and App Bridge may send one twice, so a `jti` seen before is not refused; what a
 * token can do ends when the store is no longer connected, because every request looks the store up again.
 */
final readonly class ShopifyVisitor
{
    private function __construct(public ShopifyApp $app, public ShopDomain $shop, public ?string $userId, #[\SensitiveParameter] public string $token) {}

    /** Shaped like a JWT, which no key of Trik's is. */
    public static function hasToken(Request $request): bool
    {
        return substr_count((string) $request->bearerToken(), '.') === 2;
    }

    /** Null for anything that doesn't check out: another app, another signature, expired, malformed. */
    public static function from(Request $request): ?self
    {
        $jwt = (string) $request->bearerToken();
        $claimed = SessionToken::claimed($jwt);
        $app = $claimed === null ? null : ShopifyApps::findEmbedded($claimed['client_id']);
        if ($claimed === null || $app === null) {
            return null;
        }

        try {
            $shop = ShopDomain::fromShopify($claimed['dest']);
            if ($shop->isLab()) {
                return null; // System Lab shops have no Shopify admin and no checkout
            }
            if (! $claimed['admin']) {
                SessionToken::verifyCheckout($jwt, $app->secrets, $app->clientId, $shop, now()->getTimestamp());

                return new self($app, $shop, null, $jwt);
            }
            $sub = SessionToken::verify($jwt, $app->secrets, $app->clientId, $shop, now()->getTimestamp())->claims['sub'] ?? null;
        } catch (InvalidArgumentException|InvalidSessionToken) {
            return null;
        }

        return is_string($sub) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sub) === 1 ? new self($app, $shop, $sub, $jwt) : null;
    }
}
