<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Commerce\StoreCaller;
use App\Support\Commerce\StoreCallerResolver;
use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Jobs\SetUpWooCommerceStore;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyConnect;
use Modules\Commerce\Application\StorePages\PagePermissions;
use Modules\Commerce\Application\WooCommerce\PluginConnect;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

const PLUGIN_SITE = 'https://shop.laila.example';
const PLUGIN_BACK = 'https://shop.laila.example/wp-admin/admin.php?page=trik-woocommerce';

/** What the plugin keeps on the shop's server until the seller comes back: [verifier, challenge, state]. */
function pluginSecrets(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

    return [$verifier, PluginConnect::challenge($verifier), bin2hex(random_bytes(20))];
}

function approvePlugin(array $headers, string $challenge, string $state, array $over = []): TestResponse
{
    return inboxAs($headers)->postJson('/v1/commerce/woocommerce/plugin/approve', ['site' => PLUGIN_SITE, 'return_url' => PLUGIN_BACK, 'state' => $state, 'challenge' => $challenge, ...$over]);
}

/** The shop's server, signed in as nobody. */
function swapCode(string $code, string $verifier, array $over = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->postJson('/v1/commerce/woocommerce/plugin/connect', ['code' => $code, 'verifier' => $verifier, 'site' => PLUGIN_SITE, 'name' => 'Beit El Otn',
        'consumer_key' => 'ck_'.str_repeat('a', 40), 'consumer_secret' => 'cs_'.str_repeat('b', 40), ...$over]);
}

function codeIn(TestResponse $approved): string
{
    parse_str((string) parse_url((string) $approved->json('data.redirect_url'), PHP_URL_QUERY), $q);

    return (string) $q['trik_code'];
}

beforeEach(function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_woocommerce' => 'all', 'trik.features.store_pages' => 'all']);
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34'], 'internal.example' => ['10.0.0.5']]));
    Queue::fake([SetUpWooCommerceStore::class]);
    Http::fake();
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

it('connects the store and hands the plugin its key, server to server', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $approved = approvePlugin($this->owner['headers'], $challenge, $state)->assertOk();
    $url = (string) $approved->json('data.redirect_url');
    expect($url)->toStartWith(PLUGIN_BACK.'&trik_code=')->toEndWith('&trik_state='.$state)->not->toContain('trk_live_')
        ->and(inWs($this->ws, fn () => Store::query()->count()))->toBe(0); // nothing is connected until the shop's server comes

    $r = swapCode(codeIn($approved), $verifier)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.store.name', 'Beit El Otn')->assertJsonPath('data.workspace.name', 'Laila Fashion');
    $key = (string) $r->json('data.key');
    [$store, $row] = inWs($this->ws, fn (): array => [Store::query()->sole(), StoreApiKey::query()->sole()]);
    expect($store->status)->toBe(StoreStatus::Active)->and($store->config['url'])->toBe(PLUGIN_SITE)
        ->and(json_decode((string) $store->access_token, true))->toBe(['key' => 'ck_'.str_repeat('a', 40), 'secret' => 'cs_'.str_repeat('b', 40)])
        ->and($row->scopes)->toEqualCanonicalizing(['carts:write', 'pages:read', 'pages:write'])->and($row->key_hash)->toBe(hash('sha256', $key));
    Queue::assertPushed(SetUpWooCommerceStore::class, 1);

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$key)->getJson('/v1/store-pages/summary')->assertOk();
    $this->withHeader('Authorization', 'Bearer '.$key)->getJson('/v1/store-api/orders/1')->assertForbidden(); // only what it needs
});

it('takes a code once, with its own verifier and site, for ten minutes', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    swapCode($code, $verifier)->assertCreated();
    swapCode($code, $verifier)->assertNotFound()->assertJsonPath('code', 'connect-expired');

    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    swapCode($code, pluginSecrets()[0])->assertNotFound()->assertJsonPath('code', 'connect-expired'); // whoever saw the address bar
    swapCode($code, $verifier)->assertNotFound(); // one try

    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    swapCode($code, $verifier, ['site' => 'https://other.example'])->assertNotFound();

    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    $this->travel(601)->seconds();
    swapCode($code, $verifier)->assertNotFound();
    swapCode(str_repeat('x', 48), $verifier)->assertNotFound();
});

it('sends the code only to the page of the site that asked', function (string $back): void {
    [, $challenge, $state] = pluginSecrets();
    approvePlugin($this->owner['headers'], $challenge, $state, ['return_url' => $back])->assertUnprocessable()->assertJsonPath('code', 'invalid-return');
})->with([
    'another host' => 'https://evil.example/wp-admin/admin.php?page=trik-woocommerce',
    'a look-alike' => 'https://shop.laila.example.evil.example/wp-admin/admin.php?page=trik-woocommerce',
    'a user name' => 'https://shop.laila.example@evil.example/wp-admin/admin.php?page=trik-woocommerce',
    'not https' => 'http://shop.laila.example/wp-admin/admin.php?page=trik-woocommerce',
    'another port' => 'https://shop.laila.example:8443/wp-admin/admin.php?page=trik-woocommerce',
    'another page' => 'https://shop.laila.example/wp-admin/admin.php?page=other',
    'more parameters' => 'https://shop.laila.example/wp-admin/admin.php?page=trik-woocommerce&redirect_to=//evil.example',
    'the front of the shop' => 'https://shop.laila.example/?page=trik-woocommerce',
    'a way up' => 'https://shop.laila.example/../wp-admin/admin.php?page=trik-woocommerce',
    'a fragment' => 'https://shop.laila.example/wp-admin/admin.php?page=trik-woocommerce#x',
    'a script' => 'javascript:alert(1)',
]);

it('sends the code to no other site of the same host', function (): void {
    [, $challenge, $state] = pluginSecrets();
    foreach (['https://host.example/~other/wp-admin/admin.php?page=trik-woocommerce', 'https://host.example/~lailas/wp-admin/admin.php?page=trik-woocommerce', 'https://host.example/wp-admin/admin.php?page=trik-woocommerce'] as $back) {
        approvePlugin($this->owner['headers'], $challenge, $state, ['site' => 'https://host.example/~laila', 'return_url' => $back])->assertUnprocessable()->assertJsonPath('code', 'invalid-return');
    }
    approvePlugin($this->owner['headers'], $challenge, $state, ['site' => 'https://host.example/~laila/', 'return_url' => 'https://host.example/~laila/wp-admin/admin.php?page=trik-woocommerce'])->assertOk();
});

it('takes a folder with capital letters', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state, ['site' => 'https://laila.example/Shop', 'return_url' => 'https://laila.example/Shop/wp-admin/admin.php?page=trik-woocommerce'])->assertOk());
    swapCode($code, $verifier, ['site' => 'https://laila.example/Shop'])->assertCreated();
});

it('takes a WordPress in a folder', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state, ['site' => 'https://laila.example/shop', 'return_url' => 'https://laila.example/shop/wp/wp-admin/admin.php?page=trik-woocommerce'])->assertOk());
    swapCode($code, $verifier, ['site' => 'https://laila.example/shop/'])->assertCreated();
    expect(inWs($this->ws, fn () => Store::query()->sole()->shop_domain))->toBe('laila.example/shop');
});

it('refuses an address on a private network, and secrets that are not', function (): void {
    [, $challenge, $state] = pluginSecrets();
    approvePlugin($this->owner['headers'], $challenge, $state, ['site' => 'https://internal.example', 'return_url' => 'https://internal.example/wp-admin/admin.php?page=trik-woocommerce'])->assertUnprocessable()->assertJsonPath('code', 'unsafe-url');
    approvePlugin($this->owner['headers'], 'short', $state)->assertUnprocessable()->assertJsonStructure(['errors' => ['challenge']]);
    approvePlugin($this->owner['headers'], $challenge, 'a&b=c')->assertUnprocessable()->assertJsonStructure(['errors' => ['state']]);
});

it('needs a member who may connect stores, when they approve and when the code is swapped', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    approvePlugin($agent['headers'], $challenge, $state)->assertForbidden();
    approvePlugin([...ownerWithWorkspace('Other')['headers'], 'X-Workspace-Id' => $this->ws], $challenge, $state)->assertForbidden();
    app('auth')->forgetGuards();
    $this->flushHeaders()->postJson('/v1/commerce/woocommerce/plugin/approve', [])->assertUnauthorized();

    $admin = teammate($this->ws, WorkspaceRole::Admin);
    $code = codeIn(approvePlugin($admin['headers'], $challenge, $state)->assertOk());
    $member = inboxAs($this->owner['headers'])->getJson('/v1/workspace/members')->json('data');
    $id = collect($member)->firstWhere('role', 'admin')['user_id'] ?? collect($member)->firstWhere('role', 'admin')['id'];
    inboxAs($this->owner['headers'])->deleteJson("/v1/workspace/members/{$id}")->assertSuccessful();
    swapCode($code, $verifier)->assertForbidden();
    expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
});

it('is off where the store pages, WooCommerce or the store connection are off', function (string $flag): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    config(["trik.features.{$flag}" => 'none']);
    approvePlugin($this->owner['headers'], $challenge, $state)->assertNotFound();
    swapCode($code, $verifier)->assertForbidden();
})->with(['store_pages', 'commerce', 'commerce_woocommerce']);

it('keeps a store that another workspace connected where it is', function (): void {
    $other = ownerWithWorkspace('Other');
    [$verifier, $challenge, $state] = pluginSecrets();
    swapCode(codeIn(approvePlugin($other['headers'], $challenge, $state)->assertOk()), $verifier)->assertCreated();
    swapCode(codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk()), $verifier)->assertStatus(409)->assertJsonPath('code', 'store-connected-elsewhere');
    expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
});

it('takes over a store connected by hand, and replaces its own key when connected again', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => PLUGIN_SITE, 'consumer_key' => 'ck_'.str_repeat('1', 40), 'consumer_secret' => 'cs_'.str_repeat('2', 40)])->assertAccepted();
    $store = inWs($this->ws, fn () => Store::query()->sole()->id);
    $hand = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'Carts', 'scopes' => ['carts:write']])->assertCreated()->json('data.key');

    $keys = [];
    foreach ([1, 2] as $i) {
        [$verifier, $challenge, $state] = pluginSecrets();
        $keys[] = swapCode(codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk()), $verifier)->assertCreated()->assertJsonPath('data.store.id', $store)->json('data.key');
    }
    $ping = fn (string $key): int => test()->flushHeaders()->withHeader('Authorization', 'Bearer '.$key)->getJson('/v1/store-api/ping')->status();
    app('auth')->forgetGuards();
    expect($ping($keys[0]))->toBe(401)->and($ping($keys[1]))->toBe(200)->and($ping($hand))->toBe(200)
        ->and(inWs($this->ws, fn () => Store::query()->count()))->toBe(1);
});

it('ends when the plugin is disconnected in WordPress', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $key = (string) swapCode(codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk()), $verifier)->assertCreated()->json('data.key');
    $as = fn (string $k) => test()->flushHeaders()->withHeader('Authorization', 'Bearer '.$k);
    $as($key)->deleteJson('/v1/store-pages/connection')->assertOk()->assertJsonPath('data.store_disconnected', true);
    $as($key)->getJson('/v1/store-pages/summary')->assertUnauthorized();
    expect(inWs($this->ws, fn () => Store::query()->sole()->status))->toBe(StoreStatus::Disconnected);

    // a store connected by hand, whose plugin only has a pasted key: the key goes, the store stays
    inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => 'https://hand.example', 'consumer_key' => 'ck_'.str_repeat('1', 40), 'consumer_secret' => 'cs_'.str_repeat('2', 40)])->assertAccepted();
    $store = inWs($this->ws, fn () => Store::query()->where('shop_domain', 'hand.example')->sole()->id);
    $pasted = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'WP', 'scopes' => ['pages:read', 'pages:write']])->assertCreated()->json('data.key');
    app('auth')->forgetGuards();
    $as($pasted)->deleteJson('/v1/store-pages/connection')->assertOk()->assertJsonPath('data.store_disconnected', false);
    $as($pasted)->getJson('/v1/store-pages/summary')->assertUnauthorized();
    expect(inWs($this->ws, fn () => Store::query()->findOrFail($store)->status))->toBe(StoreStatus::Active)
        ->and(inWs($this->ws, fn () => DB::table('commerce_api_keys')->whereNull('revoked_at')->count()))->toBe(0);
});

it("takes the disconnect from a store key only: a session of the store's staff never ends the connection", function (): void {
    // a caller as Shopify's session token makes it: a staff member, with the write scope
    $store = inWs($this->ws, fn () => Store::query()->create(['platform' => Platform::Shopify, 'shop_domain' => 'laila.myshopify.com', 'scopes' => 'read_orders', 'status' => StoreStatus::Active, 'installed_at' => now(), 'backfill' => ['status' => 'done']]));
    app()->bind('test.staff-session', fn (): StoreCallerResolver => new class($this->ws, $store->id) implements StoreCallerResolver
    {
        public function __construct(private string $ws, private string $store) {}

        public function recognises(Request $request): bool
        {
            return $request->bearerToken() === 'staff-session';
        }

        public function resolve(Request $request): StoreCaller
        {
            return new StoreCaller($this->ws, $this->store, 'shopify', ['type' => 'shopify_user', 'id' => '42', 'label' => null], [StoreCaller::READ, StoreCaller::WRITE]);
        }
    });
    app()->tag(['test.staff-session'], StoreCallerResolver::TAG);
    $staff = fn () => test()->flushHeaders()->withHeader('Authorization', 'Bearer staff-session');

    $staff()->getJson('/v1/store-pages/settings')->assertOk(); // the session itself works
    $staff()->deleteJson('/v1/store-pages/connection')->assertForbidden()->assertJsonPath('code', 'store-key-only');
    expect(inWs($this->ws, fn () => Store::query()->findOrFail($store->id)->status))->toBe(StoreStatus::Active);
});

it('needs a member who may do in the app what the key will do, as for a key made by hand', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $role = inboxAs($this->owner['headers'])->postJson('/v1/workspace/roles', ['name' => 'Integrations', 'permissions' => ['commerce.stores.view', 'commerce.stores.manage']])->assertCreated()->json('data.id');
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Admin]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveWorkspace::HEADER => $this->ws];
    $code = codeIn(approvePlugin($headers, $challenge, $state)->assertOk());

    // since then they only connect stores: neither the approval waiting nor a new one gives a key that confirms orders
    inboxAs($this->owner['headers'])->patchJson("/v1/workspace/members/{$user->id}", ['role' => 'custom', 'custom_role_id' => $role])->assertOk();
    swapCode($code, $verifier)->assertForbidden();
    approvePlugin($headers, $challenge, $state)->assertForbidden()->assertJsonPath('code', 'scope-not-allowed');
    expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
});

it('lets a key end itself whatever it may do and whatever is switched off', function (): void {
    $as = fn (string $k) => test()->flushHeaders()->withHeader('Authorization', 'Bearer '.$k);
    [$verifier, $challenge, $state] = pluginSecrets();
    $key = (string) swapCode(codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk()), $verifier)->assertCreated()->json('data.key');
    $store = inWs($this->ws, fn () => Store::query()->sole()->id);
    $carts = (string) inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'An install of 0.1.1', 'scopes' => ['carts:write']])->assertCreated()->json('data.key');
    app('auth')->forgetGuards();

    $as($carts)->deleteJson('/v1/store-pages/connection')->assertOk()->assertJsonPath('data.store_disconnected', false);
    $as($carts)->getJson('/v1/store-api/ping')->assertUnauthorized();
    $as($key)->getJson('/v1/store-api/ping')->assertOk(); // only itself

    config(['trik.features.store_pages' => 'none', 'trik.features.commerce_woocommerce' => 'none']); // an emergency off
    $as($key)->getJson('/v1/store-pages/summary')->assertNotFound();
    $as($key)->deleteJson('/v1/store-pages/connection')->assertOk()->assertJsonPath('data.store_disconnected', true);
    expect(inWs($this->ws, fn () => StoreApiKey::query()->whereNull('revoked_at')->count()))->toBe(0);
    $as($key)->deleteJson('/v1/store-pages/connection')->assertUnauthorized();
});

it('swaps one code at a time for a site, so two admins at once leave one working key', function (): void {
    [$verifier, $challenge, $state] = pluginSecrets();
    $code = codeIn(approvePlugin($this->owner['headers'], $challenge, $state)->assertOk());
    $lock = Cache::lock(PluginConnect::LOCK.'shop.laila.example', 30);
    expect($lock->get())->toBeTrue(); // the other admin's swap is under way
    Sleep::fake(syncWithCarbon: true);
    expect(fn () => test()->withoutExceptionHandling()->postJson('/v1/commerce/woocommerce/plugin/connect', ['code' => $code, 'verifier' => $verifier, 'site' => PLUGIN_SITE,
        'consumer_key' => 'ck_'.str_repeat('a', 40), 'consumer_secret' => 'cs_'.str_repeat('b', 40)]))->toThrow(LockTimeoutException::class);
    expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
});

it('asks the same of whoever opens the pages to a store, whichever way', function (string $missing): void {
    config(['commerce.shopify.client_id' => 'cid', 'commerce.shopify.client_secret' => 'sec', 'commerce.shopify.embedded_apps' => 'emb:emb-secret']);
    $all = ['commerce.stores.view', 'commerce.stores.manage', ...PagePermissions::all()];
    $member = teammate($this->ws, WorkspaceRole::Agent);
    $as = function (array $permissions) use ($member): void {
        $role = inWs($this->ws, fn (): string => CustomRole::query()->create(['name' => 'R '.Str::random(6), 'permissions' => $permissions])->id);
        WorkspaceMember::query()->where('user_id', $member['user']->id)->update(['role' => WorkspaceRole::Custom, 'custom_role_id' => $role]);
        app()->forgetScopedInstances();
    };
    inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => 'https://hand.example', 'consumer_key' => 'ck_'.str_repeat('1', 40), 'consumer_secret' => 'cs_'.str_repeat('2', 40)])->assertAccepted();
    $url = '/v1/commerce/stores/'.inWs($this->ws, fn () => Store::query()->sole()->id).'/api-keys';
    $old = inboxAs($this->owner['headers'])->postJson($url, ['name' => 'WP', 'scopes' => ['pages:read', 'pages:write']])->assertCreated()->json('data.id');
    [, $challenge, $state] = pluginSecrets();

    $ways = [
        'by hand' => fn () => inboxAs($member['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['pages:read', 'pages:write']])->status(),
        'replaced' => fn () => inboxAs($member['headers'])->postJson("{$url}/{$old}/rotate")->status(),
        'one button' => fn () => approvePlugin($member['headers'], $challenge, $state)->status(),
        'Shopify' => function () use ($member): int {
            try {
                app(ShopifyConnect::class)->assertCanConnect($this->ws, $member['user']->id, ShopDomain::fromShopify('laila.myshopify.com'), PagePermissions::all());

                return 200;
            } catch (InstallFailed $e) {
                return $e->reason === 'forbidden' ? 403 : 500;
            }
        },
    ];
    $as(array_values(array_diff($all, [$missing])));
    expect(array_map(fn ($way) => $way(), $ways))->toBe(['by hand' => 403, 'replaced' => 403, 'one button' => 403, 'Shopify' => 403]);
    $as($all);
    expect(array_map(fn ($way) => $way(), $ways))->toBe(['by hand' => 201, 'replaced' => 201, 'one button' => 200, 'Shopify' => 200]);
})->with(fn () => PagePermissions::all());
