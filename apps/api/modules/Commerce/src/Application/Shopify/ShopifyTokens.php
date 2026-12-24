<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\TokenGrant;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;

/**
 * The access token of a Shopify store, always one that works now. Shopify's offline tokens live an hour and come with a
 * refresh token (90 days, replaced at every refresh). for() refreshes a token about to end; adopt() takes a new one from an
 * embedded page's ID token (token exchange). Both run under one lock per store: Shopify retires the other's result when
 * a refresh and an exchange cross. A store connected before expiring tokens has no refresh token: its token is used as is.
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

        return $this->locked($store, function () use ($store): string {
            $store->refresh(); // another worker may have renewed it while this one waited
            if ($store->status !== StoreStatus::Active || $store->access_token === null) {
                throw new ShopifyCallFailed('The store is no longer connected.', null, true);
            }
            if (self::ending($store)) {
                $app = ShopifyApps::find($store->app_client_id)
                    ?? throw new ShopifyCallFailed('This store\'s Shopify app is not configured on this server.');
                $this->keep($store, $this->client->refreshToken(ShopDomain::fromShopify($store->shop_domain), $app, (string) $store->refresh_token), $app);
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

        return $this->locked($store, function () use ($store, $app, $idToken): bool {
            $store->refresh();
            if ($store->status !== StoreStatus::Active || ! self::wants($store, $app)) {
                return false; // uninstalled or disconnected meanwhile: a page left open never brings a store back
            }
            $this->keep($store, $this->client->exchangeIdToken(ShopDomain::fromShopify($store->shop_domain), $app, $idToken), $app);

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
        $store->update($columns);
    }

    /** True for an expiring token that has ended or is about to. */
    private static function ending(Store $store): bool
    {
        return $store->refresh_token !== null
            && ($store->token_expires_at === null || $store->token_expires_at->lt(now()->addSeconds(self::MARGIN_SECONDS)));
    }

    private static function wants(Store $store, ShopifyApp $app): bool
    {
        return $store->access_token === null
            || $store->refresh_token === null
            || ($store->refresh_expires_at !== null && $store->refresh_expires_at->isPast())
            || ShopifyApps::find($store->app_client_id)?->clientId !== $app->clientId;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function locked(Store $store, callable $do): mixed
    {
        try {
            return Cache::lock('commerce:shopify:token:'.$store->id, 60)->block(10, $do);
        } catch (LockTimeoutException) {
            throw new ShopifyCallFailed('Another worker is renewing this store\'s token.', 15);
        }
    }
}
