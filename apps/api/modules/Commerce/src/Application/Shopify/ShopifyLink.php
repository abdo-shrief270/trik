<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use App\Support\Cache\Durable;
use Illuminate\Support\Str;
use Modules\Commerce\Application\StorePages\PagePermissions;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;

/**
 * Linking a shop to a Trik workspace, begun inside the Shopify admin (the app installed from the App Store or an install
 * link, for a shop no workspace has). Trik's session never enters Shopify's frame, so it takes both sides:
 *
 *  1. start():   the staff member, inside Shopify, asks to link. Trik keeps (app, shop, their Shopify user id) for 30 minutes
 *                under a random code, and gives the address that opens Trik in a new tab.
 *  2. approve(): there, signed in (or just signed up), a member who may connect stores, and do what the pages let the shop's
 *                people do (PagePermissions: nobody gives more than they have), says yes for one workspace. They get
 *                six digits. Nothing is connected yet.
 *  3. finish():  the same staff member types the digits back in Shopify. Now, and only now, Shopify's token is taken
 *                (token exchange with that request's own ID token) and the store is connected.
 *
 * So the address alone links nothing: whoever it is forwarded to, or whoever sends one of their own to a seller, holds one
 * side only. The digits work five times at most, for that request, that shop and that Shopify user.
 */
final class ShopifyLink
{
    public const int DIGITS = 6;

    private const int TRIES = 5;

    public function __construct(private readonly ShopifyConnect $connect, private readonly ShopifyAdminClient $client, private readonly ShopifyTokens $tokens) {}

    /** @return array{url: string, expires_at: string} */
    public function start(ShopifyVisitor $visitor): array
    {
        $ttl = (int) config('commerce.shopify.link_ttl_seconds', 1800);
        $code = Str::random(40);
        // the last request of this person for this shop wins: an older tab's address stops working
        $old = Durable::store()->get(self::personKey($visitor));
        if (is_string($old)) {
            Durable::store()->forget($old);
        }
        $expires = now()->addSeconds($ttl);
        $this->put(self::codeKey($code), [
            'app' => $visitor->app->clientId, 'shop' => $visitor->shop->value, 'person' => $visitor->userId, 'expires' => $expires->getTimestamp(),
            'workspace_id' => null, 'user_id' => null, 'digits' => null, 'tries' => 0,
        ]);
        Durable::store()->put(self::personKey($visitor), self::codeKey($code), $ttl);

        return [
            'url' => rtrim((string) config('app.frontend_url'), '/').'/settings/stores?'.http_build_query(['connect' => 'shopify', 'shop' => $visitor->shop->value, 'link' => $code]),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /**
     * A signed-in member (commerce.stores.manage) agrees to link the shop to their workspace. $shop is the one their screen
     * named: an address whose shop was edited to look like another is refused.
     *
     * @return string the digits to type in Shopify; asked again by the same member, new ones
     *
     * @throws InstallFailed expired, shop-mismatch, forbidden, store-connected-elsewhere
     */
    public function approve(string $workspaceId, string $userId, ShopDomain $shop, string $code): string
    {
        $key = self::codeKey($code);
        $request = $this->get($key);
        if ($request === null) {
            throw new InstallFailed('expired');
        }
        if (! hash_equals((string) $request['shop'], $shop->value)) {
            throw new InstallFailed('shop-mismatch');
        }
        if ($request['user_id'] !== null && $request['user_id'] !== $userId) {
            throw new InstallFailed('expired'); // somebody else has already answered this address
        }
        $this->connect->assertCanConnect($workspaceId, $userId, $shop, PagePermissions::all());

        $digits = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);
        $this->put($key, [...$request, 'workspace_id' => $workspaceId, 'user_id' => $userId, 'digits' => self::digitsHash($key, $digits)]);

        return $digits;
    }

    /**
     * The staff member types the digits in Shopify. The request is gone after a success or after TRIES wrong answers.
     *
     * @throws InstallFailed expired, wrong-digits, forbidden, store-connected-elsewhere, shopify-error, session-expired
     */
    public function finish(ShopifyVisitor $visitor, string $digits): Store
    {
        $key = Durable::store()->get(self::personKey($visitor));
        // taken out while it is checked: two answers at once can't both count, nor go round the tries
        $request = is_string($key) ? Durable::take($key) : null;
        if (! is_string($key) || ! is_array($request) || (int) $request['expires'] <= now()->getTimestamp()
            || $request['app'] !== $visitor->app->clientId || $request['shop'] !== $visitor->shop->value || $request['person'] !== $visitor->userId) {
            throw new InstallFailed('expired');
        }
        if (! is_string($request['digits']) || ! hash_equals($request['digits'], self::digitsHash($key, $digits))) {
            $request['tries']++;
            if ($request['tries'] < self::TRIES) {
                $this->put($key, $request);
            }

            throw new InstallFailed($request['tries'] < self::TRIES ? 'wrong-digits' : 'expired');
        }

        $workspaceId = (string) $request['workspace_id'];
        $userId = (string) $request['user_id'];
        $this->connect->assertCanConnect($workspaceId, $userId, $visitor->shop, PagePermissions::all()); // they may have left the team since

        try {
            $store = $this->tokens->exclusively($visitor->shop, fn (): Store => $this->connect->connect($workspaceId, $userId, $visitor->shop,
                $this->client->exchangeIdToken($visitor->shop, $visitor->app, $visitor->token), $visitor->app));
        } catch (ShopifyCallFailed $e) {
            $this->put($key, $request); // Shopify's trouble, not the seller's: the same digits still work
            if ($e->reason === 'bad-request') {
                throw new InstallFailed('session-expired');
            }
            report($e);

            throw new InstallFailed('shopify-error');
        }
        Durable::store()->forget(self::personKey($visitor));

        return $store;
    }

    /** @return array<string, mixed>|null */
    private function get(string $key): ?array
    {
        $request = Durable::store()->get($key);

        return is_array($request) && (int) $request['expires'] > now()->getTimestamp() ? $request : null;
    }

    /** @param array<string, mixed> $request */
    private function put(string $key, array $request): void
    {
        Durable::store()->put($key, $request, max(1, (int) $request['expires'] - now()->getTimestamp()));
    }

    private static function codeKey(string $code): string
    {
        return 'commerce:shopify:link:'.hash('sha256', $code);
    }

    private static function personKey(ShopifyVisitor $visitor): string
    {
        return 'commerce:shopify:link-of:'.hash('sha256', implode('|', [$visitor->app->clientId, $visitor->shop->value, (string) $visitor->userId]));
    }

    /** Keyed: six digits alone would be read back from a plain hash. */
    private static function digitsHash(string $key, string $digits): string
    {
        return hash_hmac('sha256', $key.'|'.$digits, (string) config('app.key'));
    }
}
