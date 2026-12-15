<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WooCommerce;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Cache\Durable;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 *  - approval: Trik sends the browser to the store's /wc-auth/v1/authorize, the seller approves, and WooCommerce POSTs
 *    a new key pair to /webhooks/woocommerce/keys/{token} (single use, 30 minutes, tied to the workspace, the member
 *    and the site; the member's permission is checked again).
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
     * WooCommerce's approval page for this site.
     *
     * @param  array{url: string, domain: string}  $site
     */
    public function authorizeUrl(string $workspaceId, string $userId, array $site): string
    {
        $token = Str::random(48);
        Durable::store()->put(self::key($token), ['workspace_id' => $workspaceId, 'user_id' => $userId, 'site' => $site], (int) config('commerce.woocommerce.authorize_ttl_seconds', 1800));

        return $site['url'].'/wc-auth/v1/authorize?'.http_build_query([
            'app_name' => (string) config('commerce.woocommerce.app_name', 'Trik'),
            'scope' => 'read_write',
            'user_id' => $token,
            'return_url' => rtrim((string) config('app.frontend_url'), '/').'/settings/stores?woocommerce=connected',
            'callback_url' => ShopifyInstall::publicUrl().'/webhooks/woocommerce/keys/'.$token,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * WooCommerce's POST with the new keys: {key_id, user_id, consumer_key, consumer_secret, key_permissions}.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws InstallFailed
     */
    public function finishAuthorize(string $token, array $body): Store
    {
        $pending = strlen($token) === 48 ? Durable::store()->pull(self::key($token)) : null; // single use
        if (! is_array($pending)) {
            throw new InstallFailed('expired');
        }
        $key = $body['consumer_key'] ?? null;
        $secret = $body['consumer_secret'] ?? null;
        if (! is_string($key) || ! is_string($secret) || ! self::validKeys($key, $secret) || (string) ($body['user_id'] ?? '') !== $token
            || ! in_array($body['key_permissions'] ?? 'read_write', ['read_write', 'write'], true)) {
            throw new InstallFailed('invalid-callback');
        }

        $workspaceId = (string) $pending['workspace_id'];
        $userId = (string) $pending['user_id'];
        $access = $this->permissions->access($workspaceId, $userId);
        if ($access === null || ! $this->registry->allows($access->grants, ShopifyInstall::PERMISSION)) {
            throw new InstallFailed('forbidden');
        }

        /** @var array{url: string, domain: string} $site */
        $site = $pending['site'];

        return $this->tenant->run($workspaceId, fn (): Store => $this->connect($site, $userId, $key, $secret));
    }

    public static function validKeys(string $key, string $secret): bool
    {
        return preg_match('/^ck_[a-f0-9]{40}$/', $key) === 1 && preg_match('/^cs_[a-f0-9]{40}$/', $secret) === 1;
    }

    private static function key(string $token): string
    {
        return 'commerce:woocommerce:authorize:'.hash('sha256', $token);
    }
}
