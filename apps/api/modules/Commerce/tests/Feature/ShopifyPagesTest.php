<?php

declare(strict_types=1);

use App\Support\Cache\Durable;
use App\Support\Sharding\Catalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Modules\Channels\Application\ShopChatAddress;
use Modules\Commerce\Application\Jobs\BackfillShopifyOrders;
use Modules\Commerce\Application\Jobs\PublishShopifyButton;
use Modules\Commerce\Application\Jobs\RefreshShopifyOrder;
use Modules\Commerce\Application\Jobs\RenewShopifyToken;
use Modules\Commerce\Application\Jobs\SyncShopifyProducts;
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

require_once dirname(__DIR__).'/ShopifyHelpers.php';

const EMBED = 'https://embed.trik.test';

beforeEach(function (): void {
    config([
        'commerce.shopify.client_id' => 'cid', 'commerce.shopify.client_secret' => 'shh',
        // a pilot shop's app, and one whose secret is being rotated
        'commerce.shopify.embedded_apps' => 'emb:emb-secret, pilot:new-secret:old-secret',
        'commerce.shopify.embedded_url' => EMBED,
        'trik.features.commerce' => 'all', 'trik.features.store_pages' => 'all',
        'app.frontend_url' => 'https://app.trik.test', 'app.url' => 'https://api.trik.test',
    ]);
    Queue::fake([BackfillShopifyOrders::class, SyncShopifyProducts::class, PublishShopifyButton::class]);

    $this->owner = ownerWithWorkspace('Beit El Otn');
    $this->ws = $this->owner['workspace'];
    $this->token = ['access_token' => 'shpat_new', 'refresh_token' => 'shprt_new', 'expires_in' => 3600, 'refresh_token_expires_in' => 7776000, 'scope' => 'read_orders,write_orders,read_products'];
    $this->tokenStatus = 200;
    $this->sent = [];
    $this->meanwhile = null; // what happens in Trik while Shopify answers
    $this->admin = null;     // the Admin API's answer, when it isn't the usual one
    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $test->sent[] = $r;
        if ($test->meanwhile !== null) {
            [$do, $test->meanwhile] = [$test->meanwhile, null];
            $do();
        }
        if ($test->admin !== null && ! str_ends_with($r->url(), '/admin/oauth/access_token')) {
            return Http::response(...$test->admin);
        }

        return str_ends_with($r->url(), '/admin/oauth/access_token') ? Http::response($test->token, $test->tokenStatus) : gqlResponse([
            'currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1'], 'metafieldsSet' => ['userErrors' => []], 'metafieldsDelete' => ['userErrors' => []],
        ]);
    });
});

/** An ID token of an embedded app's page, as App Bridge sends it. */
function pageToken(array $claims = [], string $secret = 'emb-secret', string $shop = SHOP): string
{
    return sessionToken(['aud' => 'emb', ...$claims], $secret, $shop);
}

function asShopify(string $method, string $path, array $data = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->json($method, '/v1/shopify-page/'.$path, $data, ['Authorization' => 'Bearer '.($token ?? pageToken())]);
}

/** Step 1 in Shopify, and the address it opens in Trik. */
function startLink(?string $token = null): string
{
    parse_str((string) parse_url((string) asShopify('POST', 'link', token: $token)->assertCreated()->json('data.url'), PHP_URL_QUERY), $q);
    expect($q['connect'])->toBe('shopify');

    return $q['link'];
}

function agree(array $headers, string $link, string $shop = SHOP): TestResponse
{
    return inboxAs($headers)->postJson('/v1/commerce/shopify/link', ['shop' => $shop, 'link' => $link]);
}

function embeddedStore(string $ws, array $with = [], string $shop = SHOP): Store
{
    $store = connectedStore($ws, $shop);
    inWs($ws, fn () => $store->update(['installed_at' => now()->subYear(), 'app_client_id' => 'emb', 'refresh_token' => 'shprt_1', 'token_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(90), ...$with]));

    return $store;
}

/** Any job that asks Shopify something with the store's token. */
function refreshOrder(string $ws, Store $store): void
{
    app()->call([new RefreshShopifyOrder($ws, $store->id, '1'), 'handle']);
}

describe('the document in Shopify\'s frame', function (): void {
    it('may be framed by the shop\'s own admin only, and names the app that opened it', function (): void {
        $page = $this->get(EMBED.'/shopify-page?'.signedQuery(['shop' => SHOP, 'host' => 'abc', 'embedded' => '1', 'locale' => 'ar-EG', 'id_token' => pageToken()], 'emb-secret'))->assertOk();
        $csp = (string) $page->headers->get('Content-Security-Policy');

        expect($csp)->toContain('frame-ancestors https://'.SHOP.' https://admin.shopify.com')->not->toContain('*')
            ->and($page->headers->has('X-Frame-Options'))->toBeFalse()
            ->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->headers->getCookies())->toBe([])
            ->and($page->getContent())->toContain('<meta name="shopify-api-key" content="emb">')->toContain('<html lang="ar" dir="rtl">')
            ->not->toContain('emb-secret');

        // another shop of another app: another frame, another key
        $other = $this->get(EMBED.'/shopify-page/confirmation?'.signedQuery(['shop' => 'other.myshopify.com', 'locale' => 'en-US'], 'old-secret'))->assertOk();
        expect($other->headers->get('Content-Security-Policy'))->toContain('frame-ancestors https://other.myshopify.com https://admin.shopify.com')
            ->and($other->getContent())->toContain('content="pilot"')->toContain('<html lang="en" dir="ltr">');
    });

    it('can be framed by nobody when Shopify did not sign the address, or long ago', function (string $query): void {
        $page = $this->get(EMBED.'/shopify-page?'.$query)->assertForbidden();
        expect($page->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")
            ->and($page->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($page->getContent())->not->toContain('<script')->not->toContain('evil');
    })->with([
        'not signed' => [fn () => 'shop='.SHOP],
        'signed by somebody else' => [fn () => signedQuery(['shop' => SHOP], 'wrong')],
        'signed by the app that is not embedded' => [fn () => signedQuery(['shop' => SHOP], 'shh')],
        'the shop changed after signing' => [fn () => str_replace(SHOP, 'evil.myshopify.com', signedQuery(['shop' => SHOP], 'emb-secret'))],
        'old' => [fn () => signedQuery(['shop' => SHOP, 'timestamp' => (string) (now()->getTimestamp() - 3600)], 'emb-secret')],
        'not a shop' => [fn () => signedQuery(['shop' => 'evil.example;https://x'], 'emb-secret')],
    ]);

    it('is on its own host only, and nowhere without an embedded app', function (): void {
        $query = signedQuery(['shop' => SHOP], 'emb-secret');
        $this->get('https://api.trik.test/shopify-page?'.$query)->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');
        $this->get(EMBED.'/shopify-page/settings?'.$query)->assertNotFound();
        config(['commerce.shopify.embedded_apps' => '']);
        $this->get(EMBED.'/shopify-page?'.$query)->assertNotFound();
    });

    it('leaves every other answer of the API unframeable', function (): void {
        $this->getJson(EMBED.'/healthz')->assertHeader('X-Frame-Options', 'DENY');
        asShopify('GET', 'session')->assertHeader('X-Frame-Options', 'DENY');
    });
});

describe('Shopify\'s token on every request', function (): void {
    it('refuses one that does not check out, and asks App Bridge for a new one', function (Closure $token): void {
        embeddedStore($this->ws);
        asShopify('GET', 'session', token: $token())->assertUnauthorized()->assertJsonPath('code', 'invalid-session-token')
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
        expect($this->sent)->toBe([]);
    })->with([
        'wrong signature' => [fn () => pageToken(secret: 'guess')],
        'signed by another of our apps' => [fn () => pageToken(secret: 'new-secret')],
        'for the app that is not embedded' => [fn () => sessionToken()],
        'for somebody else\'s app' => [fn () => pageToken(['aud' => 'someone-else'])],
        'no algorithm' => [fn () => sessionToken(['aud' => 'emb'], 'emb-secret', header: ['alg' => 'none', 'typ' => 'JWT'])],
        'expired' => [fn () => pageToken(['exp' => now()->getTimestamp() - 30])],
        'not valid yet' => [fn () => pageToken(['nbf' => now()->getTimestamp() + 120])],
        'issued by another shop' => [fn () => pageToken(['iss' => 'https://other.myshopify.com/admin'])],
        'for a host that is no shop' => [fn () => pageToken(['dest' => 'https://evil.example', 'iss' => 'https://evil.example/admin'])],
        'a shopper\'s, from the checkout' => [fn () => pageToken(['iss' => null, 'dest' => SHOP])],
        'nobody\'s' => [fn () => pageToken(['sub' => null])],
        'garbage' => [fn () => 'a.b.c'],
        'empty' => [fn () => ''],
    ]);

    it('accepts the previous secret while an app\'s secret is being rotated', function (): void {
        asShopify('GET', 'session', token: sessionToken(['aud' => 'pilot'], 'new-secret'))->assertOk();
        asShopify('GET', 'session', token: sessionToken(['aud' => 'pilot'], 'old-secret'))->assertOk();
    });

    it('never takes a member\'s session for one, nor the token for a member', function (): void {
        inboxAs($this->owner['headers'])->getJson('/v1/shopify-page/session')->assertUnauthorized();
        app('auth')->forgetGuards();
        $this->flushHeaders()->getJson('/v1/commerce/stores', ['Authorization' => 'Bearer '.pageToken(), 'X-Workspace-Id' => $this->ws])->assertUnauthorized();
    });

    it('stops listening to an address that keeps failing', function (): void {
        foreach (range(1, 30) as $_) {
            asShopify('GET', 'session', token: 'a.b.c');
        }
        asShopify('GET', 'session')->assertTooManyRequests()->assertHeader('Retry-After');
        RateLimiter::clear('shopify-page-failures:127.0.0.1');
    });
});

describe('what a shop may use', function (): void {
    it('says linked, unlinked, or off for a workspace without the feature; nothing else about it', function (): void {
        asShopify('GET', 'session')->assertOk()->assertExactJson(['data' => ['state' => 'unlinked', 'shop' => null]])->assertHeader('Cache-Control', 'no-store, private');
        embeddedStore($this->ws);
        asShopify('GET', 'session')->assertOk()->assertExactJson(['data' => ['state' => 'linked', 'shop' => null]]);
        // the same person in another shop of theirs
        asShopify('GET', 'session', token: pageToken(shop: 'other.myshopify.com'))->assertExactJson(['data' => ['state' => 'unlinked', 'shop' => null]]);

        foreach (['store_pages', 'commerce', 'orders'] as $feature) { // what the store pages API needs
            config(['trik.features.'.$feature => 'none']);
            asShopify('GET', 'session')->assertExactJson(['data' => ['state' => 'off', 'shop' => null]]);
            config(['trik.features.'.$feature => 'all']);
        }
        expect($this->sent)->toBe([]);
    });

    it('ends with the app: a token replayed after an uninstall or a disconnect opens nothing and brings nothing back', function (): void {
        $store = embeddedStore($this->ws);
        $token = pageToken();
        asShopify('GET', 'session', token: $token)->assertJsonPath('data.state', 'linked');

        shopifyHook('app/uninstalled', ['id' => 1], secret: 'emb-secret')->assertOk();
        asShopify('GET', 'session', token: $token)->assertJsonPath('data.state', 'unlinked');
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->status)->toBe(StoreStatus::Uninstalled)->and($after->access_token)->toBeNull()->and($after->refresh_token)->toBeNull()
            ->and($this->sent)->toBe([]);
    });
});

describe('the store\'s token', function (): void {
    it('is taken with token exchange, with no redirect and no new approval, for a store connected before', function (): void {
        $store = connectedStore($this->ws); // the app connected from Trik, a token without an expiry
        $token = pageToken();
        asShopify('GET', 'session', token: $token)->assertJsonPath('data.state', 'linked');

        expect($this->sent)->toHaveCount(1)
            ->and($this->sent[0]->url())->toBe('https://'.SHOP.'/admin/oauth/access_token')
            ->and($this->sent[0]->data())->toBe(['client_id' => 'emb', 'client_secret' => 'emb-secret', 'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                'subject_token' => $token, 'subject_token_type' => 'urn:ietf:params:oauth:token-type:id_token',
                'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token', 'expiring' => 1]);
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->access_token)->toBe('shpat_new')->and($after->refresh_token)->toBe('shprt_new')->and($after->app_client_id)->toBe('emb')
            ->and($after->toArray())->not->toHaveKeys(['access_token', 'refresh_token', 'app_client_id'])
            ->and(inWs($this->ws, fn () => DB::table('commerce_stores')->value('refresh_token')))->not->toContain('shprt_new');

        // once: the next opening has nothing to take
        asShopify('GET', 'session')->assertOk();
        expect($this->sent)->toHaveCount(1);

        // the first app, removed now, no longer speaks for the store
        shopifyHook('app/uninstalled', ['id' => 1], secret: 'shh')->assertOk()->assertJsonPath('ignored', 'other-app');
        expect(inWs($this->ws, fn () => $store->fresh()->status))->toBe(StoreStatus::Active);
    });

    it('opens the page even when Shopify is down, with the token it had', function (): void {
        $store = connectedStore($this->ws);
        $this->tokenStatus = 503;
        asShopify('GET', 'session')->assertJsonPath('data.state', 'linked');
        expect(inWs($this->ws, fn () => $store->fresh()->access_token))->toBe('shpat_live');
    });

    it('is renewed before it ends, once, and kept while it is good', function (): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->addMinutes(2)]);
        $first = inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store));
        $second = inWs($this->ws, fn () => app(ShopifyTokens::class)->for(Store::query()->findOrFail($store->id)));

        expect($first)->toBe('shpat_new')->and($second)->toBe('shpat_new')->and($this->sent)->toHaveCount(1)
            ->and($this->sent[0]->data())->toBe(['client_id' => 'emb', 'client_secret' => 'emb-secret', 'grant_type' => 'refresh_token', 'refresh_token' => 'shprt_1']);
    });

    it('uses the pair another worker has just got instead of renewing again', function (): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->subMinute()]);
        inWs($this->ws, fn () => Store::query()->findOrFail($store->id)->update(['access_token' => 'shpat_other', 'refresh_token' => 'shprt_2', 'token_expires_at' => now()->addHour()]));

        expect(inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store)))->toBe('shpat_other')->and($this->sent)->toBe([]);
    });

    it('is renewed for a quiet store too, which gives it another 90 days', function (): void {
        $quiet = embeddedStore($this->ws, ['token_expires_at' => now()->subDays(31), 'refresh_expires_at' => now()->addDays(59)]);
        app()->call([new RenewShopifyToken($this->ws, $quiet->id), 'handle']);
        expect((int) now()->diffInDays(inWs($this->ws, fn () => $quiet->fresh()->refresh_expires_at)))->toBeGreaterThan(88);
    });

    it('leaves a token without an expiry as it is', function (): void {
        $store = connectedStore($this->ws);
        expect(inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store)))->toBe('shpat_live')->and($this->sent)->toBe([]);
    });

    it('reports a store whose token Shopify no longer renews as removed', function (): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->subMinute()]);
        $this->token = ['error' => 'invalid_grant'];
        $this->tokenStatus = 401;
        expect(fn () => inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store)))->toThrow(fn (ShopifyCallFailed $e) => expect($e->unauthorized)->toBeTrue());
    });

    it('says the app is gone only when Shopify says so of its refresh token', function (int $status, array $answer, bool $gone): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->subMinute()]);
        [$this->tokenStatus, $this->token] = [$status, $answer];
        expect(fn () => inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store)))->toThrow(fn (ShopifyCallFailed $e) => expect($e->unauthorized)->toBe($gone));
    })->with([
        'refused for good' => [401, ['error' => 'invalid_grant'], true],
        'our own secret is wrong' => [401, ['error' => 'invalid_client'], false],
        'our address is not on the list' => [403, ['errors' => 'Forbidden'], false],
        'Shopify is down' => [503, [], false],
    ]);

    it('is not lost to a refusal that is not about it: the store stays, and the settings say there is a problem', function (bool $expiring): void {
        $store = $expiring ? embeddedStore($this->ws) : connectedStore($this->ws);
        $this->admin = [['errors' => 'Non-expiring access tokens are no longer accepted for the Admin API'], 403];
        expect(fn () => refreshOrder($this->ws, $store))->toThrow(ShopifyCallFailed::class);
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->status)->toBe(StoreStatus::Active)->and($after->access_token)->toBe('shpat_live')->and($after->last_error)->toBe('store-error');

        $this->admin = null; // the address was added: the next call clears it
        refreshOrder($this->ws, $store);
        expect(inWs($this->ws, fn () => $store->fresh()->last_error))->toBeNull();
    })->with(['connected before' => [false], 'an expiring token' => [true]]);

    it('is renewed once when it is refused before its hour, and only then is the app said to be gone', function (): void {
        $store = embeddedStore($this->ws);
        $this->admin = [['errors' => '[API] Invalid API key or access token'], 401];
        refreshOrder($this->ws, $store);
        expect(inWs($this->ws, fn () => $store->fresh()->status))->toBe(StoreStatus::Active);

        [$this->tokenStatus, $this->token] = [401, ['error' => 'invalid_grant']];
        refreshOrder($this->ws, $store);
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->status)->toBe(StoreStatus::Uninstalled)->and($after->refresh_token)->toBeNull();
    });

    it('survives a late refusal of the token it replaced', function (): void {
        $store = connectedStore($this->ws);
        $this->admin = [['errors' => '[API] Invalid API key or access token'], 401];
        $this->meanwhile = fn () => inWs($this->ws, fn () => Store::query()->sole()->update(['access_token' => 'shpat_reconnected']));
        refreshOrder($this->ws, $store);
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->status)->toBe(StoreStatus::Active)->and($after->access_token)->toBe('shpat_reconnected');
    });

    it('is never written over what happened while Shopify answered', function (array $change, ?string $kept, StoreStatus $status): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->subMinute()]);
        $this->meanwhile = fn () => inWs($this->ws, fn () => Store::query()->sole()->update($change));
        app()->call([new RenewShopifyToken($this->ws, $store->id), 'handle']);
        $after = inWs($this->ws, fn () => $store->fresh());
        expect([$after->access_token, $after->refresh_token, $after->status])->toBe([$kept, $kept === null ? null : 'shprt_b', $status]);
    })->with([
        'the seller disconnected it' => [['status' => StoreStatus::Disconnected, ...ShopifyTokens::NONE], null, StoreStatus::Disconnected],
        'the app was removed' => [['status' => StoreStatus::Uninstalled, ...ShopifyTokens::NONE], null, StoreStatus::Uninstalled],
        'it was connected again' => [['access_token' => 'shpat_b', 'refresh_token' => 'shprt_b'], 'shpat_b', StoreStatus::Active],
    ]);

    it('works after a rollback and back: a store v1.8.0 connected again keeps that token, whatever an earlier one left', function (): void {
        $store = embeddedStore($this->ws, ['token_expires_at' => now()->subHours(5), 'access_token' => 'shpat_v18', 'installed_at' => now()->subHours(3)]);
        expect(inWs($this->ws, fn () => app(ShopifyTokens::class)->for($store)))->toBe('shpat_v18')->and($this->sent)->toBe([]);
    });

    it('is asked for by one at a time: connecting again waits for a worker\'s renewal', function (): void {
        $state = startInstall($this->owner['headers']);
        $held = null;
        $this->meanwhile = function () use (&$held): void {
            $held = ! Cache::lock('commerce:shopify:token:'.SHOP, 1)->get();
        };
        $this->get('/webhooks/shopify/oauth/callback?'.signedQuery(['code' => 'c0de', 'shop' => SHOP, 'state' => $state]))->assertRedirectContains('shopify=connected');
        expect($held)->toBeTrue()->and(Cache::lock('commerce:shopify:token:'.SHOP, 1)->get())->toBeTrue();
    });

    it('from Trik\'s own Connect is one that expires too', function (): void {
        $state = startInstall($this->owner['headers']);
        $this->get('/webhooks/shopify/oauth/callback?'.signedQuery(['code' => 'c0de', 'shop' => SHOP, 'state' => $state]))->assertRedirectContains('shopify=connected');

        expect($this->sent[0]->data())->toBe(['client_id' => 'cid', 'client_secret' => 'shh', 'code' => 'c0de', 'expiring' => 1]);
        $store = inWs($this->ws, fn () => Store::query()->sole());
        expect($store->refresh_token)->toBe('shprt_new')->and($store->app_client_id)->toBeNull()
            ->and((int) now()->diffInMinutes($store->token_expires_at))->toBeGreaterThan(57);
    });
});

describe('linking a shop to a workspace', function (): void {
    it('takes both sides: agree in Trik, then the digits in Shopify', function (): void {
        $link = startLink();
        $digits = agree($this->owner['headers'], $link)->assertOk()->assertJsonPath('data.shop_domain', SHOP)->json('data.digits');
        expect($digits)->toMatch('/^[0-9]{6}$/')->and($this->sent)->toBe([])
            ->and(inWs($this->ws, fn () => Store::query()->count()))->toBe(0); // agreeing connects nothing yet

        $wrong = $digits === '000000' ? '000001' : '000000';
        asShopify('POST', 'link/finish', ['digits' => $wrong])->assertUnprocessable()->assertJsonPath('code', 'wrong-digits');
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertOk()->assertExactJson(['data' => ['state' => 'linked', 'shop' => null]]);

        $store = inWs($this->ws, fn () => Store::query()->sole());
        expect($store->status)->toBe(StoreStatus::Active)->and($store->shop_domain)->toBe(SHOP)->and($store->app_client_id)->toBe('emb')
            ->and($store->access_token)->toBe('shpat_new')->and($store->installed_by)->toBe($this->owner['user']->id);
        Queue::assertPushed(BackfillShopifyOrders::class, 1);
        $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'commerce.store_linked')->first());
        expect(json_decode((string) $audit->data, true))->toMatchArray(['shop' => SHOP, 'shopify_user' => '42', 'channel' => 'shopify']);

        asShopify('POST', 'link/finish', ['digits' => $digits])->assertNotFound()->assertJsonPath('code', 'link-not-found'); // once
        asShopify('POST', 'link')->assertConflict()->assertJsonPath('code', 'already-linked');
    });

    it('links nothing for whoever only has the address: they get digits, the shop\'s own person has to type them', function (): void {
        $link = startLink();
        $stranger = ownerWithWorkspace('Stranger');
        $digits = agree($stranger['headers'], $link)->assertOk()->json('data.digits');

        // the stranger is not in this shop's admin: another shop, or another person of it
        asShopify('POST', 'link/finish', ['digits' => $digits], pageToken(shop: 'stranger.myshopify.com'))->assertNotFound();
        asShopify('POST', 'link/finish', ['digits' => $digits], pageToken(['sub' => '43']))->assertNotFound();
        asShopify('POST', 'link/finish', ['digits' => $digits], sessionToken(['aud' => 'pilot'], 'new-secret'))->assertNotFound();
        // and the seller can't agree to an address already answered: they start again
        agree($this->owner['headers'], $link)->assertNotFound();
        expect($this->sent)->toBe([])->and(inWs($stranger['workspace'], fn () => Store::query()->count()))->toBe(0);

        $digits = agree($this->owner['headers'], startLink())->assertOk()->json('data.digits');
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertOk();
        expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(1);
        agree($stranger['headers'], $link)->assertNotFound(); // the first address died with the second
    });

    it('gives up after five wrong answers', function (): void {
        $digits = agree($this->owner['headers'], startLink())->json('data.digits');
        $wrong = $digits === '000000' ? '000001' : '000000';
        foreach (range(1, 4) as $_) {
            asShopify('POST', 'link/finish', ['digits' => $wrong])->assertUnprocessable();
        }
        asShopify('POST', 'link/finish', ['digits' => $wrong])->assertNotFound();
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertNotFound();
        expect($this->sent)->toBe([]);
    });

    it('refuses digits before anybody agreed, an old address, and another shop\'s name on it', function (): void {
        $link = startLink();
        asShopify('POST', 'link/finish', ['digits' => '000000'])->assertUnprocessable();
        agree($this->owner['headers'], $link, 'other.myshopify.com')->assertConflict()->assertJsonPath('code', 'shop-mismatch');
        $this->travel(31)->minutes();
        agree($this->owner['headers'], $link)->assertNotFound()->assertJsonPath('code', 'link-not-found');
    });

    it('needs somebody who may connect stores, on both days', function (): void {
        $link = startLink();
        agree(teammate($this->ws, WorkspaceRole::Agent)['headers'], $link)->assertForbidden();
        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $digits = agree($admin['headers'], $link)->assertOk()->json('data.digits');
        WorkspaceMember::query()->where('user_id', $admin['user']->id)->update(['role' => WorkspaceRole::Agent]);
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertConflict()->assertJsonPath('code', 'not-allowed');
        expect($this->sent)->toBe([]);
    });

    it('needs somebody who may do in Trik what the shop\'s people will do from there', function (): void {
        $role = inboxAs($this->owner['headers'])->postJson('/v1/workspace/roles', ['name' => 'Integrations', 'permissions' => ['commerce.stores.view', 'commerce.stores.manage']])->assertCreated()->json('data.id');
        $member = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($this->owner['headers'])->patchJson("/v1/workspace/members/{$member['user']->id}", ['role' => 'custom', 'custom_role_id' => $role])->assertOk();
        $link = startLink();
        agree($member['headers'], $link)->assertForbidden()->assertJsonPath('code', 'forbidden');
        agree($this->owner['headers'], $link)->assertOk(); // the address still waits for somebody who may
    });

    it('keeps a shop in one workspace', function (): void {
        $link = startLink();
        $other = ownerWithWorkspace('Already has it');
        embeddedStore($other['workspace']);
        agree($this->owner['headers'], $link)->assertConflict()->assertJsonPath('code', 'store-connected-elsewhere');
    });

    it('keeps the digits when Shopify is the one that failed', function (): void {
        $digits = agree($this->owner['headers'], startLink())->json('data.digits');
        $this->tokenStatus = 503;
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertStatus(502);
        $this->tokenStatus = 400; // the ID token ran out on the way: App Bridge sends a new one
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertUnauthorized()->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
        $this->tokenStatus = 200;
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertOk();
    });

    it('is off with its feature', function (): void {
        $link = startLink();
        config(['trik.features.store_pages' => 'none']);
        agree($this->owner['headers'], $link)->assertNotFound();
    });

    it('never keeps the address, the digits or the ID token in clear', function (): void {
        $kept = [];
        $token = pageToken();
        $link = startLink($token);
        $digits = agree($this->owner['headers'], $link)->json('data.digits');
        $kept = json_encode(Durable::store()->get('commerce:shopify:link:'.hash('sha256', $link)));
        expect($kept)->toContain(SHOP)->not->toContain($link)->not->toContain('"'.$digits.'"')->not->toContain($token);
    });
});

describe('the theme button\'s address', function (): void {
    it('is given to the shop when it changed, and only for an embedded app', function (): void {
        $store = embeddedStore($this->ws);
        asShopify('GET', 'session')->assertOk();
        Queue::assertNotPushed(PublishShopifyButton::class); // no number yet: nothing to say

        inWs($this->ws, fn () => $store->update(['config' => ['button_url' => 'https://wa.me/200000000']]));
        asShopify('GET', 'session')->assertOk();
        Queue::assertPushed(PublishShopifyButton::class, 1);

        expect(inWs($this->ws, fn () => app(ShopChatAddress::class)->url()))->toBeNull();
        app()->call([new PublishShopifyButton($this->ws, $store->id), 'handle']);
        expect(end($this->sent)['query'])->toContain('metafieldsDelete')
            ->and(inWs($this->ws, fn () => $store->fresh()->config['button_url']))->toBeNull();
    });

    it('is given again to a new installation: the first one took its own away with it', function (): void {
        $store = embeddedStore($this->ws, ['status' => StoreStatus::Uninstalled, 'config' => ['button_url' => 'https://wa.me/200000000', 'pages_tested_at' => 'x'], 'last_error' => 'credentials-rejected']);
        $digits = agree($this->owner['headers'], startLink())->json('data.digits');
        asShopify('POST', 'link/finish', ['digits' => $digits])->assertOk();
        $after = inWs($this->ws, fn () => $store->fresh());
        expect($after->config)->toBe(['pages_tested_at' => 'x'])->and($after->last_error)->toBeNull();

        inWs($this->ws, fn () => $store->fresh()->update(['config' => ['button_url' => 'https://wa.me/200000000'], 'app_client_id' => null]));
        asShopify('GET', 'session')->assertOk(); // the embedded app takes over from the one connected in Trik
        expect(inWs($this->ws, fn () => $store->fresh()->config))->toBe([]);
    });
});
