<?php

declare(strict_types=1);

use App\Support\Cache\Durable;
use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Jobs\WriteBackWooCommerceOrder;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ConsentHelpers.php';

const WOO_SITE = 'https://shop.laila.example';
const WOO_KEY = 'ck_0123456789abcdef0123456789abcdef01234567';
const WOO_SECRET = 'cs_0123456789abcdef0123456789abcdef01234567';

function wooOrder(array $overrides = []): array
{
    $o = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/woocommerce_order.json'), true);
    $now = now()->subMinutes(3)->utc()->format('Y-m-d\TH:i:s');

    return array_replace($o, ['date_created_gmt' => $now, 'date_modified_gmt' => $now], $overrides);
}

/** A delivery as WooCommerce sends it: the raw body signed with the webhook's secret. */
function wooHook(string $path, string $topic, array|string $payload, string $secret): TestResponse
{
    $body = is_string($payload) ? $payload : (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', $path, [], [], [], [
        'CONTENT_TYPE' => is_string($payload) ? 'application/x-www-form-urlencoded' : 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WC_WEBHOOK_TOPIC' => $topic, 'HTTP_X_WC_WEBHOOK_SOURCE' => WOO_SITE.'/',
        'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
    ], $body);
}

/** Connects the shop with keys; returns [store, webhook path, webhook secret] from what Trik registered. */
function wooConnected(array $owner): array
{
    inboxAs($owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertAccepted();
    $hook = collect(test()->calls)->first(fn (array $c): bool => $c[0] === 'POST' && str_ends_with($c[1], '/webhooks'));

    return [inWs($owner['workspace'], fn () => Store::query()->sole()), (string) parse_url($hook[2]['delivery_url'], PHP_URL_PATH), $hook[2]['secret']];
}

/**
 * Starts WooCommerce's approval as $owner; the browser keeps the consent cookie. Returns [the keys callback path, the
 * token, the browser's nonce].
 */
function wooApproval(array $owner): array
{
    $response = inboxAs($owner['headers'])->postJson('/v1/commerce/woocommerce/authorize', ['url' => WOO_SITE])->assertOk();
    $nonce = keepConsentCookie($response, BrowserBinding::WOOCOMMERCE);
    parse_str((string) parse_url((string) $response->json('data.authorize_url'), PHP_URL_QUERY), $q);

    return [(string) parse_url($q['callback_url'], PHP_URL_PATH), $q['user_id'], $nonce];
}

beforeEach(function (): void {
    config([
        'trik.features.commerce' => 'all', 'trik.features.commerce_woocommerce' => 'all',
        'app.url' => 'https://api.trik.test', 'app.frontend_url' => 'https://app.trik.test',
    ]);
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34'], 'internal.example' => ['10.0.0.5'], 'meta.example' => ['169.254.169.254']]));
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->calls = [];
    $this->orders = [];
    $this->products = [];
    $this->respond = null;

    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $test->calls[] = [$r->method(), $path, $r->data(), $r->header('Authorization')[0] ?? null];
        if ($test->respond instanceof Closure && ($answer = ($test->respond)($r, $path)) !== null) {
            return $answer;
        }
        if ($r->method() === 'GET' && str_ends_with($path, '/wc/v3/orders')) {
            return Http::response($test->orders, 200, ['X-WP-TotalPages' => '1']);
        }
        if ($r->method() === 'GET' && str_ends_with($path, '/wc/v3/products')) {
            return Http::response($test->products, 200, ['X-WP-TotalPages' => '1']);
        }
        if ($r->method() === 'GET' && str_ends_with($path, '/wc/v3/webhooks')) {
            return Http::response([['id' => 11, 'name' => 'Trik: order.created'], ['id' => 12, 'name' => 'Seller hook']], 200, ['X-WP-TotalPages' => '1']);
        }

        return Http::response(['id' => 1]);
    });
});

describe('connecting', function (): void {
    it('connects with REST keys: keys encrypted, old Trik webhooks replaced, webhooks signed with a fresh secret, 90 days imported', function (): void {
        $this->orders = [wooOrder()];
        $this->products = [['id' => 93, 'name' => 'Linen dress', 'sku' => 'LD-01', 'price' => '475', 'status' => 'publish', 'stock_quantity' => 4, 'date_modified_gmt' => '2026-12-14T10:00:00', 'permalink' => WOO_SITE.'/p/93']];
        [$store, $path, $secret] = wooConnected($this->owner);

        $raw = inWs($this->ws, fn () => DB::table('commerce_stores')->first(['access_token', 'webhook_secret', 'webhook_token_hash']));
        expect($store->platform->value)->toBe('woocommerce')
            ->and($store->shop_domain)->toBe('shop.laila.example')
            ->and($store->config['url'])->toBe(WOO_SITE)
            ->and($raw->access_token)->not->toContain(WOO_SECRET)
            ->and($raw->webhook_secret)->not->toContain($secret)
            ->and($raw->webhook_token_hash)->toBe(hash('sha256', basename($path)))
            ->and($path)->toMatch('#^/webhooks/woocommerce/[A-Za-z0-9]{48}$#')
            ->and($store->backfill['status'])->toBe('done')
            ->and($store->backfill['count'])->toBe(1)
            ->and($store->last_error)->toBeNull();

        $calls = collect($this->calls)->map(fn (array $c): string => $c[0].' '.$c[1])->all();
        expect($calls)->toContain('DELETE /wp-json/wc/v3/webhooks/11')
            ->and($calls)->not->toContain('DELETE /wp-json/wc/v3/webhooks/12')
            ->and(collect($this->calls)->where(1, '/wp-json/wc/v3/webhooks')->where(0, 'POST')->map(fn (array $c): string => $c[2]['topic'])->values()->all())
            ->toBe(['order.created', 'order.updated', 'customer.created', 'customer.updated', 'product.created', 'product.updated', 'product.deleted'])
            ->and($this->calls[0][3])->toBe('Basic '.base64_encode(WOO_KEY.':'.WOO_SECRET));

        inWs($this->ws, function (): void {
            $order = Order::query()->sole();
            expect($order->source->value)->toBe('woocommerce')
                ->and($order->number)->toBe('#727')
                ->and($order->total)->toBe(101000)
                ->and($order->customer_phone)->toBe('201012345678')
                ->and($order->address['governorate'] ?? null)->toBe('GZ')
                ->and(DB::table('commerce_products')->value('title'))->toBe('Linen dress');
        });
        inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()
            ->assertJsonPath('data.0.url', WOO_SITE)->assertJsonPath('data.0.counts.products', 1)
            ->assertJsonPath('data.0.settings', ['write_status' => true, 'write_address' => true, 'write_items' => true, 'write_payment' => true])
            ->assertJsonMissingPath('data.0.access_token')->assertJsonMissingPath('data.0.webhook_secret');
    });

    it('refuses private, metadata, non-https and malformed shop addresses (SSRF), and keys that are not WooCommerce keys', function (string $url, string $reason): void {
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => $url, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])
            ->assertUnprocessable()->assertJsonPath('code', 'unsafe-url')->assertJsonPath('reason', $reason);
        expect($this->calls)->toBe([]);
    })->with([
        ['http://shop.laila.example', 'scheme'],
        ['https://127.0.0.1', 'host'],
        ['https://localhost', 'host'],
        ['https://internal.example', 'private-address'],
        ['https://meta.example', 'private-address'],
        ['https://shop.laila.example:8443', 'port'],
        ['https://user:pw@shop.laila.example', 'credentials'],
    ]);

    it('validates keys, is for store managers only, and keeps a store to one workspace', function (): void {
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => 'ck_short', 'consumer_secret' => WOO_SECRET])->assertUnprocessable();
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($agent['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertForbidden();

        wooConnected($this->owner);
        $other = ownerWithWorkspace('Copycat');
        inboxAs($other['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE.'/wp-admin/', 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])
            ->assertConflict()->assertJsonPath('code', 'store-connected-elsewhere');
    });

    it('is off where the flag is off', function (): void {
        config(['trik.features.commerce_woocommerce' => 'none']);
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertNotFound();
    });

    it("connects through WooCommerce's approval page: keys posted back, then the starting browser returns", function (): void {
        $response = inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/authorize', ['url' => 'shop.laila.example'])->assertOk();
        keepConsentCookie($response, BrowserBinding::WOOCOMMERCE);
        $url = (string) $response->json('data.authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        expect(str_starts_with($url, WOO_SITE.'/wc-auth/v1/authorize?'))->toBeTrue()
            ->and($q['scope'])->toBe('read_write')
            ->and($q['return_url'])->toBe('https://api.trik.test/webhooks/woocommerce/return');
        $callback = (string) parse_url($q['callback_url'], PHP_URL_PATH);

        $this->flushHeaders()->postJson($callback, ['consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET, 'user_id' => 'someone-else', 'key_permissions' => 'read_write'])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid-callback');
        // the token was used up by the refused attempt: the seller starts again
        $this->flushHeaders()->postJson($callback, ['consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET, 'user_id' => $q['user_id']])->assertNotFound();

        [$callback, $token] = wooApproval($this->owner);
        $this->flushHeaders()->postJson($callback, ['key_id' => 1, 'user_id' => $token, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET, 'key_permissions' => 'read_write'])->assertOk();
        // the keys wait, encrypted; nothing is connected before the browser comes back
        expect((string) Durable::store()->get('commerce:woocommerce:keys:'.hash('sha256', $token)))->not->toContain(WOO_SECRET)->not->toContain(WOO_KEY)
            ->and(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
        // a second POST for the same approval is refused (the first one wins)
        $this->flushHeaders()->postJson($callback, ['user_id' => $token, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertUnprocessable();

        $back = $this->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))->assertRedirectContains('https://app.trik.test/settings/stores?woocommerce=connected&store=');
        expect($back->getCookie(BrowserBinding::name(BrowserBinding::WOOCOMMERCE), false)?->getExpiresTime())->toBeLessThan(now()->getTimestamp())
            ->and(inWs($this->ws, fn () => Store::query()->sole()->status))->toBe(StoreStatus::Active);
        // replayed return: single use
        $this->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))
            ->assertRedirect('https://app.trik.test/settings/stores?woocommerce_error=expired');
    });

    it('refuses an approval link forwarded to someone else: their keys never reach the workspace (#564 review)', function (): void {
        [$callback, $token, $nonce] = wooApproval($this->owner);
        // the store's owner approves in their browser: WooCommerce posts the keys, then sends that browser back
        $this->flushHeaders()->postJson($callback, ['key_id' => 7, 'user_id' => $token, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET, 'key_permissions' => 'read_write'])->assertOk();
        $page = browserWith()->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))->assertForbidden();
        expect($page->getContent())->toContain('Nothing was connected');

        // the member who sent the link can't finish it afterwards: the first return decided, the keys are gone
        browserWith([BrowserBinding::name(BrowserBinding::WOOCOMMERCE) => $nonce])
            ->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))
            ->assertRedirect('https://app.trik.test/settings/stores?woocommerce_error=expired');
        expect(Durable::store()->get('commerce:woocommerce:keys:'.hash('sha256', $token)))->toBeNull()
            ->and(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);

        // nor by returning before the keys arrive (the first return decides): the approval is over
        [$callback, $token] = wooApproval($this->owner);
        $this->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))
            ->assertRedirect('https://app.trik.test/settings/stores?woocommerce_error=not-received');
        $this->flushHeaders()->postJson($callback, ['user_id' => $token, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertNotFound();
        expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
    });

    it('says when the seller declines, and when the approval has expired', function (): void {
        [, $token] = wooApproval($this->owner);
        $this->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 0, 'user_id' => $token]))
            ->assertRedirect('https://app.trik.test/settings/stores?woocommerce_error=denied');

        [$callback, $token] = wooApproval($this->owner);
        $this->travel(31)->minutes();
        $this->flushHeaders()->postJson($callback, ['user_id' => $token, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertNotFound();
        $this->get('/webhooks/woocommerce/return?'.http_build_query(['success' => 1, 'user_id' => $token]))
            ->assertRedirect('https://app.trik.test/settings/stores?woocommerce_error=expired');
        expect(inWs($this->ws, fn () => Store::query()->count()))->toBe(0);
    });

    it('refuses an answer over the size cap, in plain words (#564 review)', function (): void {
        config(['commerce.woocommerce.max_response_bytes' => 2048]);
        $this->respond = fn (Request $r, string $path) => Http::response(str_repeat('x', 4096));
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertAccepted();

        inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()
            ->assertJsonPath('data.0.health.last_error', 'response-too-large');
    });

    it('marks the store when WooCommerce refuses the keys, in plain words', function (): void {
        $this->respond = fn (Request $r, string $path) => Http::response(['code' => 'woocommerce_rest_cannot_view'], 401);
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/woocommerce/connect', ['url' => WOO_SITE, 'consumer_key' => WOO_KEY, 'consumer_secret' => WOO_SECRET])->assertAccepted();

        inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()
            ->assertJsonPath('data.0.health.last_error', 'credentials-rejected');
    });
});

describe('webhooks', function (): void {
    it('imports orders, products and customers from signed deliveries; refuses forged ones; answers the ping', function (): void {
        [, $path, $secret] = wooConnected($this->owner);

        wooHook($path, 'order.created', wooOrder(['id' => 800, 'number' => '800']), 'attacker')->assertUnauthorized()->assertJsonPath('code', 'invalid-signature');
        wooHook('/webhooks/woocommerce/'.Str::random(48), 'order.created', wooOrder(), $secret)->assertNotFound();
        wooHook($path, 'order.created', 'webhook_id=17', $secret)->assertOk();

        wooHook($path, 'order.created', wooOrder(['id' => 800, 'number' => '800']), $secret)->assertOk();
        wooHook($path, 'order.created', wooOrder(['id' => 800, 'number' => '800']), $secret)->assertOk(); // the same delivery again
        wooHook($path, 'product.updated', ['id' => 94, 'name' => 'Scarf', 'price' => '120.50', 'status' => 'publish', 'date_modified_gmt' => '2026-12-15T09:00:00'], $secret)->assertOk();
        wooHook($path, 'customer.created', ['id' => 26, 'first_name' => 'Mona', 'last_name' => 'Adel', 'email' => 'mona@example.com', 'billing' => ['phone' => '01012345678'], 'orders_count' => 2, 'date_modified_gmt' => '2026-12-15T09:00:00'], $secret)->assertOk();
        wooHook($path, 'coupon.created', ['id' => 1], $secret)->assertOk()->assertJsonPath('ignored', true);

        inWs($this->ws, function (): void {
            expect(Order::query()->where('number', '#800')->count())->toBe(1)
                ->and(DB::table('commerce_products')->where('external_id', '94')->value('price'))->toBe(12050)
                ->and(DB::table('commerce_customers')->value('phone'))->toBe('201012345678');
        });
        // a delivery for another workspace's store never lands here
        $other = ownerWithWorkspace('Other');
        expect(inWs($other['workspace'], fn () => Order::query()->count()))->toBe(0);
    });

    it('applies an older version of an order never over a newer one', function (): void {
        [, $path, $secret] = wooConnected($this->owner);
        wooHook($path, 'order.updated', wooOrder(['id' => 801, 'status' => 'cancelled', 'date_modified_gmt' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s')]), $secret)->assertOk();
        wooHook($path, 'order.updated', wooOrder(['id' => 801, 'status' => 'processing', 'date_modified_gmt' => now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s')]), $secret)->assertOk();

        expect(inWs($this->ws, fn () => Order::query()->sole()->status))->toBe(OrderStatus::Cancelled);
    });
});

describe('write-back', function (): void {
    it('sets the order status and adds a private note when Trik confirms or cancels', function (): void {
        [$store, $path, $secret] = wooConnected($this->owner);
        wooHook($path, 'order.created', wooOrder(['id' => 802, 'status' => 'on-hold']), $secret)->assertOk();
        $order = inWs($this->ws, fn () => Order::query()->sole());
        $this->calls = [];

        inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Confirmed, null, 'agent'));

        $calls = collect($this->calls)->map(fn (array $c): array => [$c[0], $c[1], $c[2]['status'] ?? null])->all();
        expect($calls)->toContain(['PUT', '/wp-json/wc/v3/orders/802', 'processing'])
            ->and(collect($this->calls)->firstWhere(1, '/wp-json/wc/v3/orders/802/notes')[2]['customer_note'])->toBeFalse();

        // the seller turns it off
        inboxAs($this->owner['headers'])->patchJson("/v1/commerce/stores/{$store->id}", ['settings' => ['write_status' => false]])->assertOk();
        $this->calls = [];
        inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Cancelled, null, 'agent'));
        expect(collect($this->calls)->where(0, 'PUT')->all())->toBe([]);
    });

    describe('what was agreed', function (): void {
        // a WooCommerce that keeps what it is told, as WC_REST_Orders_Controller does: lines by id, 0 removes, totals from the lines
        beforeEach(function (): void {
            [$this->store, $this->hook, $this->hookSecret] = wooConnected($this->owner);
            $this->woo = wooOrder(['id' => 810, 'number' => '810', 'date_modified_gmt' => now()->subMinutes(3)->utc()->format('Y-m-d\TH:i:s'), 'shipping_lines' => [['id' => 9, 'method_id' => 'flat_rate', 'total' => '60.00']]]);
            $this->notes = [];
            $this->catalogue = [
                ['id' => 93, 'type' => 'simple', 'name' => 'Linen dress', 'sku' => 'LD-01', 'price' => '475'],
                ['id' => 971, 'type' => 'variation', 'parent_id' => 97, 'name' => 'Abaya - L', 'sku' => 'AB-L', 'price' => '900', 'attributes' => [['name' => 'Size', 'option' => 'L']]],
            ];
            $this->loseAnswer = false;
            $test = $this;
            $this->respond = function (Request $r, string $path) use ($test) {
                if (str_ends_with($path, '/orders/810/notes')) {
                    if ($r->method() === 'POST') {
                        array_unshift($test->notes, ['id' => count($test->notes) + 1, 'note' => $r['note'], 'customer_note' => $r['customer_note']]);
                    }

                    return Http::response($test->notes);
                }
                if (str_ends_with($path, '/orders/810') && $r->method() === 'PUT') {
                    foreach ($r['line_items'] ?? [] as $line) {
                        $at = collect($test->woo['line_items'])->search(fn (array $l): bool => $l['id'] === ($line['id'] ?? null));
                        if ($at === false) {
                            $p = collect($test->catalogue)->firstWhere('id', $line['variation_id'] ?? $line['product_id']);
                            $test->woo['line_items'][] = ['id' => 400 + count($test->woo['line_items']), 'name' => $p['name'], 'sku' => $p['sku'], ...$line, 'price' => $line['total'] / $line['quantity'],
                                'meta_data' => array_map(fn (array $a): array => ['key' => 'pa', 'display_key' => $a['name'], 'display_value' => $a['option']], $p['attributes'] ?? [])];
                        } elseif ($line['quantity'] === 0) {
                            array_splice($test->woo['line_items'], $at, 1);
                        } else {
                            $test->woo['line_items'][$at] = [...$test->woo['line_items'][$at], ...$line, 'price' => $line['total'] / $line['quantity']];
                        }
                    }
                    foreach (['shipping', 'billing'] as $k) {
                        $test->woo[$k] = [...$test->woo[$k], ...($r[$k] ?? [])];
                    }
                    if (isset($r['shipping_lines'])) {
                        $test->woo['shipping_total'] = $r['shipping_lines'][0]['total'];
                    }
                    $test->woo['meta_data'] = $r['meta_data'] ?? $test->woo['meta_data'] ?? [];
                    $test->woo['total'] = number_format(array_sum(array_map(fn (array $l): float => (float) $l['total'], $test->woo['line_items'])) + (float) $test->woo['shipping_total'], 2, '.', '');
                    $test->woo['date_modified_gmt'] = now()->utc()->format('Y-m-d\TH:i:s');
                    if ($test->loseAnswer) {
                        $test->loseAnswer = false;
                        throw new ConnectionException('timed out');
                    }
                }
                if (str_ends_with($path, '/orders/810')) {
                    return Http::response($test->woo);
                }
                if (str_ends_with($path, '/products')) {
                    return Http::response(array_values(array_filter($test->catalogue, fn (array $p): bool => $p['sku'] === ($r['sku'] ?? null))), 200, ['X-WP-TotalPages' => '1']);
                }

                return null;
            };
            wooHook($this->hook, 'order.created', $this->woo, $this->hookSecret)->assertOk();
            $this->order = inWs($this->ws, fn () => Order::query()->sole());
            $this->calls = [];
            $this->manage = fn (Closure $fn) => inWs($this->ws, fn () => $fn(app(ManageOrder::class), $this->order->id));
            $this->told = fn (string $type): array => inWs($this->ws, fn () => DB::table('orders_events')->where('type', $type)->orderBy('created_at')->orderBy('id')->pluck('data')->map(fn (string $d): array => json_decode($d, true))->all());
            $this->again = fn (string $what) => app(TenantContext::class)->run($this->ws, fn () => WriteBackWooCommerceOrder::dispatchSync($this->ws, $this->order->id, $what));
            $this->puts = fn (): array => array_values(array_map(fn (array $c): array => $c[2], array_filter($this->calls, fn (array $c): bool => $c[0] === 'PUT')));
        });

        it('changes the items on the order, once, for the agreed total', function (): void {
            $this->loseAnswer = true;
            ($this->manage)(fn (ManageOrder $m, string $id) => $m->editItems($id, [
                new OrderItemInput('Linen dress', 1, 47500, 'LD-01', 'Size: M'), new OrderItemInput('Abaya', 1, 90000, 'AB-L', 'L'),
            ], 5000, 10000, null));
            ($this->again)('items'); // the answer got lost: the retry finds the change made

            expect(($this->puts)())->toEqual([['line_items' => [
                ['id' => 315, 'quantity' => 1, 'subtotal' => '475.00', 'total' => '440.45'],
                ['product_id' => 97, 'variation_id' => 971, 'quantity' => 1, 'subtotal' => '900.00', 'total' => '834.55'],
            ], 'shipping_lines' => [['id' => 9, 'total' => '50.00']]]])
                ->and($this->woo['total'])->toBe('1325.00')->and(inWs($this->ws, fn () => $this->order->refresh()->items_synced_at))->not->toBeNull();

            // the webhook of the change: imported, never written again
            $this->woo['date_modified_gmt'] = now()->addSecond()->utc()->format('Y-m-d\TH:i:s');
            wooHook($this->hook, 'order.updated', $this->woo, $this->hookSecret)->assertOk();
            expect(($this->puts)())->toHaveCount(1)->and(inWs($this->ws, fn () => $this->order->refresh()->total))->toBe(132500);
        });

        it('leaves an order that changed there, has fees, or wants a product it cannot be sure of', function (array $given, array $item, string $reason): void {
            $this->woo = array_replace_recursive($this->woo, $given);
            ($this->manage)(fn (ManageOrder $m, string $id) => $m->editItems($id, [new OrderItemInput(...$item)], null, null, null));
            expect(($this->puts)())->toBe([])->and(($this->told)('store_update_failed')[0])->toMatchArray(['store' => 'woocommerce', 'what' => 'items', 'reason' => $reason]);
        })->with([
            'changed there' => [['line_items' => [['quantity' => 5]]], ['Linen dress', 1, 47500, 'LD-01', 'Size: M'], 'changed-in-store'],
            'a fee' => [['total' => '1025.00'], ['Linen dress', 1, 47500, 'LD-01', 'Size: M'], 'total-differs'],
            'shipped there' => [['status' => 'completed'], ['Linen dress', 1, 47500, 'LD-01', 'Size: M'], 'not-editable'],
            'another size than the SKU\'s' => [[], ['Abaya', 1, 90000, 'AB-L', 'XL'], 'product-not-found'],
            'no SKU' => [[], ['Abaya', 1, 90000], 'product-not-found'],
        ]);

        it('says what was paid in a note and custom fields, once', function (): void {
            ($this->manage)(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
            ($this->again)('payment');
            expect($this->notes)->toHaveCount(1)->and($this->notes[0]['note'])->toBe('تريك: العميل دفع مقدم 200 ج.م. المطلوب تحصيله عند الاستلام: 810 ج.م.')->and($this->notes[0]['customer_note'])->toBeFalse()
                ->and($this->woo['meta_data'])->toBe([['key' => 'trik_amount_paid', 'value' => '200.00'], ['key' => 'trik_amount_to_collect', 'value' => '810.00']])
                ->and(($this->told)('store_updated'))->toEqual([['store' => 'woocommerce', 'what' => ['payment-note']]]);

            // WooCommerce still says the full amount: the courier doesn't get it back
            $this->woo['date_modified_gmt'] = now()->addSecond()->utc()->format('Y-m-d\TH:i:s');
            wooHook($this->hook, 'order.updated', $this->woo, $this->hookSecret)->assertOk();
            expect(inWs($this->ws, fn () => $this->order->refresh()->cod_amount))->toBe(81000);
        });

        it('puts a fixed address on the order, unless it was changed there', function (): void {
            $fix = fn (string $street) => inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$this->order->id}", ['address' => ['governorate' => 'GZ', 'area' => 'الدقي', 'street' => $street, 'floor' => '3']])->assertOk();
            $fix('شارع مصدق');
            expect(($this->puts)())->toEqual([['shipping' => ['address_1' => 'شارع مصدق', 'address_2' => 'الدور 3', 'city' => 'الدقي', 'country' => 'EG', 'state' => 'EGGZ']]])
                ->and($this->notes)->toHaveCount(1);

            $this->woo = array_replace_recursive($this->woo, ['shipping' => ['address_1' => 'عنوان تاني']]);
            $fix('شارع النيل');
            expect(($this->puts)())->toHaveCount(1)->and(($this->told)('store_update_failed')[0]['reason'])->toBe('changed-in-store');
        });
    });
});
