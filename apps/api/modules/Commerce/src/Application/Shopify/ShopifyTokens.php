<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\TokenGrant;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;

/**
 * The access token of a Shopify store, always one that works now. Shopify's offline tokens live an hour and come with a
 * refresh token (90 days, replaced at every refresh). for() refreshes a token about to end; adopt() takes a new one from an
 * embedded page's ID token (token exchange). Both, and every way to connect (exclusively()), run under one lock per shop:
 * Shopify retires the other's result when a refresh and an exchange cross. What Shopify gave is written only over the token
 * it replaces (keep()): an uninstall or a new connection in the meantime wins. A refresh whose answer was lost is harmless:
 * the refresh token it used works until the newer one is used. A store connected before expiring tokens has no refresh
 * token: its token is used as is.
 *
 * Call inside the store's workspace.
 */
final class ShopifyTokens
{
    /** A token with less than this left is renewed first: a job may use it for a while. */
    public const int MARGIN_SECONDS = 300;

    public function __construct(private readonly ShopifyAdminClient $client) {}

    /**
     * @throws ShopifyCallFailed unauthorized when Shopify no longer renews it (the app was removed, or 90 idle days)
     */
    public function for(Store $store): string
    {
        if (! self::ending($store)) {
            return (string) $store->access_token;
        }

        $shop = ShopDomain::fromShopify($store->shop_domain);

        return $this->exclusively($shop, function () use ($store, $shop): string {
            $store->refresh(); // another worker may have renewed it while this one waited
            self::assertConnected($store);
            if (self::ending($store)) {
                $app = ShopifyApps::find($store->app_client_id)
                    ?? throw new ShopifyCallFailed('This store\'s Shopify app is not configured on this server.');
                $this->keep($store, $this->client->refreshToken($shop, $app, (string) $store->refresh_token), $app);
            }

            return (string) $store->access_token;
        });
    }

    /**
     * An embedded page opened for a connected store: takes a token from this app when the store has none that lasts (a token
     * from another of Trik's apps, one without an expiry, or one Shopify no longer renews). True when a new token was taken.
     *
     * @throws ShopifyCallFailed
     */
    public function adopt(Store $store, ShopifyApp $app, #[\SensitiveParameter] string $idToken): bool
    {
        if (! self::wants($store, $app)) {
            return false;
        }

        $shop = ShopDomain::fromShopify($store->shop_domain);

        return $this->exclusively($shop, function () use ($store, $shop, $app, $idToken): bool {
            $store->refresh();
            if ($store->status !== StoreStatus::Active || ! self::wants($store, $app)) {
                return false; // uninstalled or disconnected meanwhile: a page left open never brings a store back
            }
            $this->keep($store, $this->client->exchangeIdToken($shop, $app, $idToken), $app);

            return true;
        });
    }

    /**
     * The columns a grant fills on a store.
     *
     * @return array<string, mixed>
     */
    public static function columns(TokenGrant $grant, ShopifyApp $app): array
    {
        return [
            'access_token' => $grant->accessToken,
            'refresh_token' => $grant->refreshToken,
            'token_expires_at' => $grant->expiresAt === null ? null : Carbon::createFromTimestampUTC($grant->expiresAt),
            'refresh_expires_at' => $grant->refreshExpiresAt === null ? null : Carbon::createFromTimestampUTC($grant->refreshExpiresAt),
            'app_client_id' => ShopifyApps::isPrimary($app->clientId) ? null : $app->clientId,
            'scopes' => $grant->scope,
        ];
    }

    /** What a store keeps of its token once it is no longer connected: nothing. */
    public const array NONE = ['access_token' => null, 'refresh_token' => null, 'token_expires_at' => null, 'refresh_expires_at' => null];

    private function keep(Store $store, TokenGrant $grant, ShopifyApp $app): void
    {
        $columns = self::columns($grant, $app);
        if ($grant->scope === '') {
            unset($columns['scopes']); // a refresh may leave it out: what was granted stays
        }
        if ($columns['app_client_id'] !== $store->app_client_id && isset($store->config['button_url'])) {
            $columns['config'] = array_diff_key($store->config, ['button_url' => true]); // given to the other app's theme button (PublishShopifyButton)
        }
        DB::transaction(function () use ($store, $columns): void {
            $now = Store::query()->lockForUpdate()->find($store->id);
            if ($now?->status === StoreStatus::Active && $now->access_token === $store->access_token && $now->refresh_token === $store->refresh_token) {
                $now->update($columns);
            }
        });
        $store->refresh();
        self::assertConnected($store);
    }

    private static function assertConnected(Store $store): void
    {
        if ($store->status !== StoreStatus::Active || $store->access_token === null) {
            throw new ShopifyCallFailed('The store is no longer connected.', null, true);
        }
    }

    /**
     * Whether the store's token is the expiring kind. A release from before expiring tokens, back for a while after a
     * rollback, connects a store without touching the refresh token of an earlier connection: that one is not this token's.
     */
    private static function expires(Store $store): bool
    {
        return $store->refresh_token !== null
            && ($store->token_expires_at === null || $store->installed_at === null || $store->installed_at->lte($store->token_expires_at));
    }

    /** True for an expiring token that has ended or is about to. */
    private static function ending(Store $store): bool
    {
        return self::expires($store)
            && ($store->token_expires_at === null || $store->token_expires_at->lt(now()->addSeconds(self::MARGIN_SECONDS)));
    }

    private static function wants(Store $store, ShopifyApp $app): bool
    {
        return $store->access_token === null
            || ! self::expires($store)
            || ($store->refresh_expires_at !== null && $store->refresh_expires_at->isPast())
            || ShopifyApps::find($store->app_client_id)?->clientId !== $app->clientId;
    }

    /**
     * Runs $do while nothing else asks Shopify for a token of this shop.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     *
     * @throws ShopifyCallFailed when another worker holds it for long
     */
    public function exclusively(ShopDomain $shop, callable $do): mixed
    {
        try {
            return Cache::lock('commerce:shopify:token:'.$shop->value, 60)->block(10, $do);
        } catch (LockTimeoutException) {
            throw new ShopifyCallFailed('Another worker is renewing this store\'s token.', 15);
        }
    }
}
