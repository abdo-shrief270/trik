<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Jobs\BackfillShopifyOrders;
use Modules\Commerce\Application\Jobs\SyncShopifyProducts;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\InvalidSessionToken;
use Modules\Commerce\Domain\Shopify\SessionToken;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifySignature;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * Connecting a Shopify store (OAuth authorization code grant, offline token).
 *
 * start():            a signed-in member asks to connect a shop; Trik remembers (workspace, user, shop, the hash of the
 *                     browser's nonce cookie) under a random single-use state for 10 minutes and sends the browser to
 *                     Shopify's consent screen.
 * startFromShopify(): Shopify opened the app URL for a shop no workspace has (App Store, install link): the same, bound
 *                     to the browser only, no workspace.
 * finish():           Shopify sends the browser back with a code. Nothing is trusted until Shopify's HMAC, the shop
 *                     domain, the age, the state (single use, same shop), the browser's nonce and the member's
 *                     permission all check out; then the code becomes a token, stored encrypted, and the backfill is
 *                     queued. An unbound grant becomes a pending install (token encrypted, 30 minutes) instead.
 * claim():            a signed-in member, in the browser that installed, takes the pending install into a workspace.
 */
final class ShopifyInstall
{
    public const PERMISSION = 'commerce.stores.manage';

    public function __construct(
        private readonly ShopifyAdminClient $client,
        private readonly StoreRouter $router,
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * A member connects a shop from Trik: the flow is bound to their workspace, to them and to their browser
     * ($browserHash, BrowserBinding::SHOPIFY).
     */
    public function start(string $workspaceId, string $userId, ShopDomain $shop, string $browserHash): string
    {
        self::assertConfigured();

        $route = $this->router->byShop(Platform::Shopify, $shop->value);
        if ($route !== null && $route['workspace_id'] !== $workspaceId) {
            throw Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace. Disconnect it there first.');
        }

        return $this->authorizeUrl($shop, ['workspace_id' => $workspaceId, 'user_id' => $userId, 'shop' => $shop->value, 'browser' => $browserHash]);
    }

    /**
     * An install started in Shopify (App Store, install link, admin) of a shop no workspace has: Shopify wants OAuth at
     * once, before any screen of Trik's. The grant is bound to this browser only, with no workspace: finish() keeps the
     * token as a pending install, and only a signed-in member in the same browser can claim() it into a workspace.
     */
    public function startFromShopify(ShopDomain $shop, string $browserHash): string
    {
        self::assertConfigured();

        return $this->authorizeUrl($shop, ['workspace_id' => null, 'user_id' => null, 'shop' => $shop->value, 'browser' => $browserHash]);
    }

    /**
     * @param  array<string, mixed>  $query  the callback's query string, as Shopify sent it
     * @param  string|null  $browserNonce  the BrowserBinding::SHOPIFY cookie this browser sent
     * @return Store|PendingInstall the connected store (a flow a member started), or the install waiting to be claimed
     *
     * @throws InstallFailed
     */
    public function finish(array $query, ?string $browserNonce): Store|PendingInstall
    {
        if (! ShopifySignature::verifyQuery($query, self::secrets())) {
            throw new InstallFailed('invalid-signature');
        }

        try {
            $shop = ShopDomain::fromShopify(is_string($query['shop'] ?? null) ? $query['shop'] : '');
        } catch (InvalidArgumentException) {
            throw new InstallFailed('invalid-shop');
        }

        $timestamp = is_numeric($query['timestamp'] ?? null) ? (int) $query['timestamp'] : 0;
        if (abs(now()->getTimestamp() - $timestamp) > self::maxAge()) {
            throw new InstallFailed('expired');
        }

        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $pending = $state === '' ? null : Durable::take(self::stateKey($state)); // single use, whatever happens next
        if (! is_array($pending) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            throw new InstallFailed('expired');
        }
        if (! hash_equals((string) $pending['shop'], $shop->value)) {
            throw new InstallFailed('shop-mismatch');
        }
        // a link forwarded to someone else, or opened in another browser, connects nothing (#564 review)
        if (! BrowserBinding::matches($pending['browser'] ?? null, $browserNonce)) {
            throw new InstallFailed('browser-mismatch');
        }

        $code = is_string($query['code'] ?? null) ? $query['code'] : '';

        if (($pending['workspace_id'] ?? null) === null) {
            if ($code === '') {
                throw new InstallFailed('denied');
            }

            return $this->keepPending($shop, $this->exchange($shop, $code));
        }

        $workspaceId = (string) $pending['workspace_id'];
        $userId = (string) $pending['user_id'];
        $this->assertCanConnect($workspaceId, $userId, $shop);
        if ($code === '') {
            throw new InstallFailed('denied'); // the seller pressed Cancel on Shopify's screen
        }

        return $this->connect($workspaceId, $userId, $shop, $this->exchange($shop, $code));
    }

    /**
     * A signed-in member takes the install waiting in their browser (BrowserBinding::SHOPIFY_CLAIM) into their workspace.
     * Single use: the pending install is gone whatever the outcome.
     *
     * @throws InstallFailed expired, shop-mismatch, forbidden, store-connected-elsewhere
     */
    public function claim(string $workspaceId, string $userId, ShopDomain $shop, ?string $browserNonce): Store
    {
        $pending = $browserNonce === null ? null : Durable::take(self::claimKey($browserNonce));
        if (! is_array($pending) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            throw new InstallFailed('expired');
        }
        if (! hash_equals((string) $pending['shop'], $shop->value)) {
            throw new InstallFailed('shop-mismatch');
        }
        $this->assertCanConnect($workspaceId, $userId, $shop);

        try {
            $token = Crypt::decryptString((string) $pending['token']);
        } catch (DecryptException) {
            throw new InstallFailed('expired'); // APP_KEY changed meanwhile: install again
        }

        return $this->connect($workspaceId, $userId, $shop, ['access_token' => $token, 'scope' => (string) $pending['scope']]);
    }

    /** @param array{access_token: string, scope: string} $granted */
    private function keepPending(ShopDomain $shop, array $granted): PendingInstall
    {
        $ttl = (int) config('commerce.shopify.claim_ttl_seconds', 1800);
        [$hash, $cookie] = BrowserBinding::issue(BrowserBinding::SHOPIFY_CLAIM, $ttl);
        Durable::store()->put('commerce:shopify:claim:'.$hash, [
            'shop' => $shop->value,
            'token' => Crypt::encryptString($granted['access_token']), // never in the cache in clear
            'scope' => $granted['scope'],
            'expires' => now()->getTimestamp() + $ttl,
        ], $ttl);

        return new PendingInstall($shop->value, $cookie);
    }

    /** @throws InstallFailed forbidden, store-connected-elsewhere */
    private function assertCanConnect(string $workspaceId, string $userId, ShopDomain $shop): void
    {
        // the member may have lost the permission (or left) since they clicked "Connect"
        $access = $this->permissions->access($workspaceId, $userId);
        if ($access === null || ! $this->registry->allows($access->grants, self::PERMISSION)) {
            throw new InstallFailed('forbidden');
        }

        $route = $this->router->byShop(Platform::Shopify, $shop->value);
        if ($route !== null && $route['workspace_id'] !== $workspaceId) {
            throw new InstallFailed('store-connected-elsewhere');
        }
    }

    /**
     * @return array{access_token: string, scope: string}
     *
     * @throws InstallFailed shopify-error
     */
    private function exchange(ShopDomain $shop, string $code): array
    {
        try {
            return $this->client->exchangeCode($shop, $code);
        } catch (ShopifyCallFailed $e) {
            report($e);

            throw new InstallFailed('shopify-error');
        }
    }

    /**
     * @param  array{access_token: string, scope: string}  $granted
     *
     * @throws InstallFailed store-connected-elsewhere
     */
    private function connect(string $workspaceId, string $userId, ShopDomain $shop, array $granted): Store
    {
        return $this->tenant->run($workspaceId, function () use ($shop, $granted, $userId): Store {
            try {
                $store = DB::transaction(function () use ($shop, $granted, $userId): Store {
                    /** @var Store $store */
                    $store = Store::query()->firstOrNew(['platform' => Platform::Shopify, 'shop_domain' => $shop->value]);
                    $store->fill([
                        'access_token' => $granted['access_token'],
                        'scopes' => $granted['scope'],
                        'status' => StoreStatus::Active,
                        'installed_by' => $userId,
                        'installed_at' => now(),
                        'uninstalled_at' => null,
                    ])->save();

                    BackfillShopifyOrders::dispatch($store->workspace_id, $store->id)->afterCommit();
                    if (in_array('read_products', array_map('trim', explode(',', (string) $granted['scope'])), true)) {
                        SyncShopifyProducts::dispatch($store->workspace_id, $store->id)->afterCommit(); // #116
                    }

                    return $store;
                });
            } catch (UniqueConstraintViolationException) {
                // another workspace connected the same shop a moment ago
                throw new InstallFailed('store-connected-elsewhere');
            }

            return $store;
        });
    }

    /** @param array{workspace_id: ?string, user_id: ?string, shop: string, browser: string} $pending */
    private function authorizeUrl(ShopDomain $shop, array $pending): string
    {
        $state = Str::random(40);
        Durable::store()->put(self::stateKey($state), [...$pending, 'expires' => now()->getTimestamp() + self::maxAge()], self::maxAge());

        return "https://{$shop->value}/admin/oauth/authorize?".http_build_query([
            'client_id' => (string) config('commerce.shopify.client_id'),
            'scope' => (string) config('commerce.shopify.scopes'),
            'redirect_uri' => self::callbackUrl(),
            'state' => $state,
        ]);
    }

    public static function maxAge(): int
    {
        return (int) config('commerce.shopify.oauth_max_age_seconds', 600);
    }

    /**
     * The app URL Shopify opens (install link, app list, admin): the shop, signed by Shopify. The query's HMAC and age
     * always; and when Shopify sends a session token (`id_token`, an HS256 JWT), the whole token too: signature (any of
     * the app's secrets, so a rotation keeps working), audience (our client id), time window (SessionToken::LEEWAY) and
     * `dest` / `iss` naming exactly this shop. Only the app's own secrets sign a launch: the System Lab's secret signs
     * lab webhooks, never this (ADR 0014).
     *
     * @param  array<string, mixed>  $query
     *
     * @throws InstallFailed invalid-signature, expired, invalid-shop, shop-mismatch
     */
    public function verifyAppLaunch(array $query): ShopDomain
    {
        if (! ShopifySignature::verifyQuery($query, self::secrets())) {
            throw new InstallFailed('invalid-signature');
        }
        $timestamp = is_numeric($query['timestamp'] ?? null) ? (int) $query['timestamp'] : 0;
        if (abs(now()->getTimestamp() - $timestamp) > self::maxAge()) {
            throw new InstallFailed('expired');
        }

        try {
            $shop = ShopDomain::fromShopify(is_string($query['shop'] ?? null) ? $query['shop'] : '');
        } catch (InvalidArgumentException) {
            throw new InstallFailed('invalid-shop');
        }

        if (array_key_exists('id_token', $query)) {
            $token = $query['id_token'];
            if (! is_string($token) || $token === '') {
                throw new InstallFailed('invalid-signature');
            }
            try {
                SessionToken::verify($token, self::secrets(), (string) config('commerce.shopify.client_id'), $shop, now()->getTimestamp());
            } catch (InvalidSessionToken $e) {
                throw new InstallFailed($e->reason);
            }
        }

        return $shop;
    }

    /**
     * The System Lab's Shopify signing secret (ADR 0014): `SHOPIFY_LAB_SECRET`, or derived from the app key. Accepted
     * only for lab shops (`trik-lab-*`) of sandbox workspaces, never for a real store. Set `SHOPIFY_LAB_SECRET` in
     * production so an APP_KEY rotation (#362) doesn't change it.
     */
    public static function labSecret(): string
    {
        return self::labSecrets()[0];
    }

    /**
     * The lab secrets a delivery may be signed with: `SHOPIFY_LAB_SECRET` alone when it is set; otherwise the ones
     * derived from APP_KEY and from each of APP_PREVIOUS_KEYS, so a rotation doesn't refuse what was signed before it.
     *
     * @return non-empty-list<string>
     */
    public static function labSecrets(): array
    {
        $configured = (string) config('commerce.shopify.lab_secret', '');
        if ($configured !== '') {
            return [$configured];
        }
        $keys = [(string) config('app.key'), ...array_map('strval', (array) config('app.previous_keys', []))];

        return array_values(array_map(fn (string $key): string => hash_hmac('sha256', 'trik-system-lab:shopify', $key), $keys));
    }

    /** @return list<string> */
    public static function secrets(): array
    {
        return array_values(array_filter([
            (string) config('commerce.shopify.client_secret'),
            (string) config('commerce.shopify.previous_client_secret'),
        ]));
    }

    public static function callbackUrl(): string
    {
        return self::publicUrl().'/webhooks/shopify/oauth/callback';
    }

    public static function publicUrl(): string
    {
        return rtrim((string) (config('commerce.public_url') ?: config('app.url')), '/');
    }

    public static function assertConfigured(): void
    {
        if ((string) config('commerce.shopify.client_id') === '' || self::secrets() === []) {
            throw Problem::make(503, 'shopify-not-configured', 'The Shopify app is not configured on this server.');
        }
    }

    private static function stateKey(string $state): string
    {
        return 'commerce:shopify:oauth:'.hash('sha256', $state);
    }

    private static function claimKey(string $browserNonce): string
    {
        return 'commerce:shopify:claim:'.BrowserBinding::hash($browserNonce);
    }
}
