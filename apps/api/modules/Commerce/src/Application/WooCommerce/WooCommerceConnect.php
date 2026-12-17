<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WooCommerce;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Cache\Durable;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Jobs\SetUpWooCommerceStore;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * Connecting a WooCommerce store (#118), two ways that end the same:
 *  - keys: the seller pastes a Read/Write REST API key pair (WooCommerce › Settings › Advanced › REST API);
 *  - approval: Trik sends the browser to the store's /wc-auth/v1/authorize, the seller approves, WooCommerce POSTs a
 *    new key pair to /webhooks/woocommerce/keys/{token} (kept encrypted, not yet used), then sends the browser to
 *    /webhooks/woocommerce/return. The store connects only there, and only in the browser that started the approval
 *    (BrowserBinding::WOOCOMMERCE); single use, 30 minutes, tied to the workspace, the member (permission checked again)
 *    and the site.
 * The keys are stored encrypted; SetUpWooCommerceStore then checks them, registers the signed webhooks and imports.
 * The site address is SSRF-checked (SafeUrl) here and on every later call.
 */
final class WooCommerceConnect
{
    public function __construct(
        private readonly SafeUrl $safe,
        private readonly StoreRouter $router,
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * "laila.com", "https://laila.com/shop/" → https://laila.com/shop and its key laila.com/shop.
     *
     * @return array{url: string, domain: string}
     *
     * @throws UnsafeUrl
     */
    public function site(string $input): array
    {
        $input = trim($input);
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $input) !== 1) {
            $input = 'https://'.$input;
        }
        $parts = parse_url($input);
        if (! is_array($parts) || ! isset($parts['host'])) {
            throw new UnsafeUrl('invalid', 'Not a valid address.');
        }
        $path = rtrim((string) preg_replace('#/(wp-admin|wp-json)(/.*)?$#', '', $parts['path'] ?? ''), '/');
        $url = strtolower((string) ($parts['scheme'] ?? 'https')).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').$path;
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrl('credentials', 'Addresses with a user name or password are not allowed.');
        }
        $this->safe->check($url);

        return ['url' => $url, 'domain' => mb_substr(strtolower($parts['host']).$path, 0, 255)];
    }

    /**
     * Stores the keys and queues the set-up. Must run inside the workspace.
     *
     * @param  array{url: string, domain: string}  $site
     *
     * @throws InstallFailed store-connected-elsewhere
     */
    public function connect(array $site, string $userId, string $key, string $secret): Store
    {
        $workspaceId = $this->tenant->require();
        $route = $this->router->byShop(Platform::WooCommerce, $site['domain']);
        if ($route !== null && $route['workspace_id'] !== $workspaceId) {
            throw new InstallFailed('store-connected-elsewhere');
        }

        try {
            return DB::transaction(function () use ($site, $userId, $key, $secret): Store {
                /** @var Store $store */
                $store = Store::query()->firstOrNew(['platform' => Platform::WooCommerce, 'shop_domain' => $site['domain']]);
                $store->fill([
                    'name' => $store->name ?? $site['domain'],
                    'access_token' => json_encode(['key' => $key, 'secret' => $secret], JSON_THROW_ON_ERROR),
                    'scopes' => 'read_write',
                    'status' => StoreStatus::Active,
                    'installed_by' => $userId,
                    'installed_at' => now(),
                    'uninstalled_at' => null,
                    'config' => [...($store->config ?? []), 'url' => $site['url']],
                    'backfill' => ['status' => 'queued'],
                    'last_error' => null, 'last_error_detail' => null, 'last_error_at' => null,
                ])->save();

                SetUpWooCommerceStore::dispatch($store->workspace_id, $store->id)->afterCommit();

                return $store;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InstallFailed('store-connected-elsewhere');
        }
    }

    /**
     * WooCommerce's approval page for this site. $browserHash: the hash of the BrowserBinding::WOOCOMMERCE nonce set in the
     * member's browser.
     *
     * @param  array{url: string, domain: string}  $site
     */
    public function authorizeUrl(string $workspaceId, string $userId, array $site, string $browserHash): string
    {
        $token = Str::random(48);
        Durable::store()->put(self::key($token), [
            'workspace_id' => $workspaceId, 'user_id' => $userId, 'site' => $site, 'browser' => $browserHash, 'expires' => now()->getTimestamp() + self::maxAge(),
        ], self::maxAge());

        return $site['url'].'/wc-auth/v1/authorize?'.http_build_query([
            'app_name' => (string) config('commerce.woocommerce.app_name', 'Trik'),
            'scope' => 'read_write',
            'user_id' => $token,
            // WooCommerce sends the browser here with ?success=1&user_id=<token> once it has POSTed the keys
            'return_url' => ShopifyInstall::publicUrl().'/webhooks/woocommerce/return',
            'callback_url' => ShopifyInstall::publicUrl().'/webhooks/woocommerce/keys/'.$token,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function maxAge(): int
    {
        return (int) config('commerce.woocommerce.authorize_ttl_seconds', 1800);
    }

    /**
     * WooCommerce's POST with the new keys (server to server): {key_id, user_id, consumer_key, consumer_secret,
     * key_permissions}. The keys are only kept (encrypted, until the approval expires): nothing is connected until the
     * browser that started the approval comes back (finishReturn). A refused POST ends the approval.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws InstallFailed expired, invalid-callback, forbidden
     */
    public function receiveKeys(string $token, array $body): void
    {
        $pending = strlen($token) === 48 ? Durable::store()->get(self::key($token)) : null;
        if (! is_array($pending) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            throw new InstallFailed('expired');
        }
        $key = $body['consumer_key'] ?? null;
        $secret = $body['consumer_secret'] ?? null;
        if (! is_string($key) || ! is_string($secret) || ! self::validKeys($key, $secret) || (string) ($body['user_id'] ?? '') !== $token
            || ! in_array($body['key_permissions'] ?? 'read_write', ['read_write', 'write'], true)) {
            Durable::store()->forget(self::key($token));
            throw new InstallFailed('invalid-callback');
        }
        if (! $this->canConnect((string) $pending['workspace_id'], (string) $pending['user_id'])) {
            Durable::store()->forget(self::key($token));
            throw new InstallFailed('forbidden');
        }

        $ttl = max(1, (int) $pending['expires'] - now()->getTimestamp());
        // add(): the first POST wins; the keys never sit in the cache in clear
        if (! Durable::store()->add(self::keysKey($token), Crypt::encryptString(json_encode(['key' => $key, 'secret' => $secret], JSON_THROW_ON_ERROR)), $ttl)) {
            throw new InstallFailed('invalid-callback');
        }
    }

    /**
     * WooCommerce sends the approving browser back (?success=1&user_id=<token>). The first return decides, single use: it
     * must carry the BrowserBinding::WOOCOMMERCE cookie of the browser that started the approval, and the keys must already
     * be here (WooCommerce POSTs them before it redirects), so a return before them ends the approval too.
     *
     * @throws InstallFailed expired, browser-mismatch, denied, not-received, forbidden, store-connected-elsewhere
     */
    public function finishReturn(string $token, bool $approved, ?string $browserNonce): Store
    {
        $pending = strlen($token) === 48 ? Durable::store()->pull(self::key($token)) : null;
        $sealed = strlen($token) === 48 ? Durable::store()->pull(self::keysKey($token)) : null;
        if (! is_array($pending) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            throw new InstallFailed('expired');
        }
        // the keys were posted to Trik whoever approved: only the browser that asked for them may attach them (#564 review)
        if (! BrowserBinding::matches($pending['browser'] ?? null, $browserNonce)) {
            throw new InstallFailed('browser-mismatch');
        }
        if (! $approved) {
            throw new InstallFailed('denied');
        }
        if (! is_string($sealed)) {
            throw new InstallFailed('not-received');
        }
        try {
            $keys = json_decode(Crypt::decryptString($sealed), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new InstallFailed('not-received');
        }

        $workspaceId = (string) $pending['workspace_id'];
        $userId = (string) $pending['user_id'];
        if (! is_array($keys) || ! is_string($keys['key'] ?? null) || ! is_string($keys['secret'] ?? null)) {
            throw new InstallFailed('not-received');
        }
        if (! $this->canConnect($workspaceId, $userId)) {
            throw new InstallFailed('forbidden');
        }

        /** @var array{url: string, domain: string} $site */
        $site = $pending['site'];

        return $this->tenant->run($workspaceId, fn (): Store => $this->connect($site, $userId, $keys['key'], $keys['secret']));
    }

    private function canConnect(string $workspaceId, string $userId): bool
    {
        $access = $this->permissions->access($workspaceId, $userId);

        return $access !== null && $this->registry->allows($access->grants, ShopifyInstall::PERMISSION);
    }

    public static function validKeys(string $key, string $secret): bool
    {
        return preg_match('/^ck_[a-f0-9]{40}$/', $key) === 1 && preg_match('/^cs_[a-f0-9]{40}$/', $secret) === 1;
    }

    private static function key(string $token): string
    {
        return 'commerce:woocommerce:authorize:'.hash('sha256', $token);
    }

    private static function keysKey(string $token): string
    {
        return 'commerce:woocommerce:keys:'.hash('sha256', $token);
    }
}
