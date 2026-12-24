<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WooCommerce;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Cache\Durable;
use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Commerce\Application\DisconnectStore;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\StoreApi\StoreApiKeys;
use Modules\Commerce\Application\StorePages\PagePermissions;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Workspaces\Application\AuditLog;

/**
 * Connecting WooCommerce from the WordPress plugin with one button (drawing WC2): no key is copied, shown or put in an
 * address. As OAuth's authorization code with PKCE, the plugin being the client:
 *
 *  1. The plugin sends the seller's browser to `{web}/connect/woocommerce` with its site, the address to come back to, a
 *     `state` it keeps, and `challenge` = base64url(SHA-256(verifier)); the verifier stays on the shop's server.
 *  2. The seller, signed in to Trik with permission to manage stores, sees which site asks and approves for a workspace:
 *     approve() answers the return address with a one-time code (10 minutes). The address must be the plugin's own admin
 *     page on the site that asked: a code never goes anywhere else.
 *  3. The plugin checks the state and swaps the code, server to server, with the verifier and a WooCommerce REST key it
 *     made for Trik: exchange() connects the store (as a pasted key does) and answers the store API key, once.
 *
 * A code is good for one try, whatever its outcome, and is worth nothing without the verifier. Trik keeps only its hash.
 */
final class PluginConnect
{
    public const array KEY_SCOPES = ['carts:write', 'pages:read', 'pages:write'];

    /** With the site's domain: one swap at a time, so two admins at once can't leave a key nobody knows of. */
    public const string LOCK = 'commerce:woocommerce:plugin:connect:';

    private const string KEY_NAME = 'WordPress plugin';

    public function __construct(
        private readonly WooCommerceConnect $connect,
        private readonly StoreApiKeys $keys,
        private readonly DisconnectStore $disconnect,
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly AuditLog $audit,
    ) {}

    /**
     * The plugin's own page in the admin of the site that asks, and nothing else: same host, below the site's own folder (a host
     * may hold several sites), its admin.php, no other parameter.
     */
    public static function returnsTo(string $returnUrl, string $siteUrl): bool
    {
        $back = parse_url($returnUrl);
        $site = parse_url($siteUrl);

        return is_array($back) && is_array($site) && strlen($returnUrl) <= 500
            && ($back['scheme'] ?? '') === 'https' && ! isset($back['user']) && ! isset($back['pass']) && ! isset($back['fragment'])
            && strtolower($back['host'] ?? '') === strtolower($site['host'] ?? '-') && ($back['port'] ?? 443) === ($site['port'] ?? 443)
            && preg_match('#^(/[A-Za-z0-9._~-]+)*/wp-admin/admin\.php$#D', $back['path'] ?? '') === 1 && ! str_contains($back['path'] ?? '', '..')
            && str_starts_with($back['path'] ?? '', rtrim($site['path'] ?? '', '/').'/')
            && ($back['query'] ?? '') === 'page=trik-woocommerce';
    }

    /**
     * The member approved. Call inside their workspace, after the permission check.
     *
     * @param  array{url: string, domain: string}  $site  checked (WooCommerceConnect::site)
     * @return string where to send the browser
     */
    public function approve(string $userId, array $site, string $returnUrl, string $state, string $challenge): string
    {
        $code = Str::random(48);
        Durable::store()->put(self::slot($code), [
            'workspace_id' => $this->tenant->require(), 'user_id' => $userId, 'site' => $site, 'challenge' => $challenge, 'expires' => now()->getTimestamp() + self::maxAge(),
        ], self::maxAge());

        return $returnUrl.'&'.http_build_query(['trik_code' => $code, 'trik_state' => $state], '', '&', PHP_QUERY_RFC3986);
    }

    public static function maxAge(): int
    {
        return min(600, max(60, (int) config('commerce.woocommerce.plugin_code_ttl_seconds', 600)));
    }

    /**
     * The shop's server swaps the code. The WooCommerce key is the one the plugin made for Trik.
     *
     * @param  array{code: string, verifier: string, site: string, name: string|null, consumer_key: string, consumer_secret: string}  $given
     * @return array{store: Store, key: string, workspace_id: string}
     *
     * @throws InstallFailed expired (any code that isn't good, for whatever reason), forbidden, store-connected-elsewhere
     * @throws LockTimeoutException another swap for this site has taken 10 seconds
     */
    public function exchange(array $given): array
    {
        $pending = strlen($given['code']) === 48 ? Durable::take(self::slot($given['code'])) : null;
        if (! is_array($pending) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()
            || ! hash_equals((string) $pending['challenge'], self::challenge($given['verifier']))
            || ! hash_equals(self::same((string) $pending['site']['url']), self::same($given['site']))) {
            throw new InstallFailed('expired');
        }
        $ws = (string) $pending['workspace_id'];
        $userId = (string) $pending['user_id'];
        if (! $this->mayConnect($ws, $userId) || WorkspaceStatus::suspended($ws) || ! self::open($ws)) {
            throw new InstallFailed('forbidden'); // since they approved
        }
        /** @var array{url: string, domain: string} $site */
        $site = $pending['site'];

        $connect = fn (): array => $this->tenant->run($ws, function () use ($site, $userId, $given): array {
            $store = $this->connect->connect($site, $userId, $given['consumer_key'], $given['consumer_secret']);
            $old = $store->config['plugin_key_id'] ?? null;
            $before = is_string($old) ? StoreApiKey::query()->where('store_id', $store->id)->find($old) : null;
            if ($before !== null) {
                $this->keys->revoke($store, $before, $userId); // connected again: the key the plugin had before is of no use to anyone
            }
            [$row, $key] = $this->keys->create($store, self::KEY_NAME, self::KEY_SCOPES, $userId);
            $store->update([
                'config' => [...($store->config ?? []), 'plugin_key_id' => $row->id, 'via_plugin' => true],
                ...($given['name'] !== null && $store->name === $site['domain'] ? ['name' => $given['name']] : []),
            ]);

            return [$store, $key];
        });
        [$store, $key] = Cache::lock(self::LOCK.$site['domain'], 30)->block(10, $connect);
        $this->audit->workspace($ws, 'commerce.plugin_connected', $userId, null, ['store_id' => $store->id, 'site' => $site['domain']]);

        return ['store' => $store, 'key' => $key, 'workspace_id' => $ws];
    }

    /**
     * The plugin was disconnected or deleted in WordPress: its key stops at once, and so does the store when the plugin had
     * connected it (its WooCommerce key goes with the plugin). A store connected by hand stays.
     *
     * @return bool whether the store was disconnected too
     */
    public function disconnect(string $storeId, string $keyId): bool
    {
        $store = Store::query()->findOrFail($storeId);
        $key = StoreApiKey::query()->where('store_id', $storeId)->find($keyId);
        if ($key !== null) {
            $this->keys->revoke($store, $key, null);
        }
        $whole = ($store->config['via_plugin'] ?? false) === true && ($store->config['plugin_key_id'] ?? null) === $keyId;
        if ($whole) {
            $this->disconnect->handle($storeId);
        }
        $this->audit->workspace($store->workspace_id, 'commerce.plugin_disconnected', null, null, ['store_id' => $storeId, 'key' => $key?->prefix, 'store_disconnected' => $whole]);

        return $whole;
    }

    /** Whether the member may connect stores, and do in the app what the plugin's key will do (as for a key made by hand). */
    public function mayConnect(string $workspaceId, string $userId): bool
    {
        $access = $this->permissions->access($workspaceId, $userId);
        if ($access === null) {
            return false;
        }
        $needed = [ShopifyInstall::PERMISSION, ...PagePermissions::all()];

        return array_filter($needed, fn (string $p): bool => ! $this->registry->allows($access->grants, $p)) === [];
    }

    public static function open(string $workspaceId): bool
    {
        return Features::enabled('commerce', $workspaceId) && Features::enabled('commerce_woocommerce', $workspaceId) && Features::enabled('store_pages', $workspaceId) && Features::enabled('orders', $workspaceId);
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** A site's address, to compare: the host has no case, and the code is already tied to the verifier. */
    private static function same(string $site): string
    {
        return rtrim(strtolower(trim($site)), '/');
    }

    private static function slot(string $code): string
    {
        return 'commerce:woocommerce:plugin:'.hash('sha256', $code);
    }
}
