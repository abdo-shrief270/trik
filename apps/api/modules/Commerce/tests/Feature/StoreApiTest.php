<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/StoreApiHelpers.php';

beforeEach(function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_custom' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    Http::fake(); // nothing here may call out
    RateLimiter::clear('store-api-failures:127.0.0.1');
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

describe('keys', function (): void {
    it('shows a key once, keeps only its hash, and lists it without the secret part', function (): void {
        [$store, $key] = customStore($this->owner);
        expect($key)->toMatch('/^trk_live_[0-9a-f]{8}_[A-Za-z0-9]{40}$/');

        $raw = inWs($this->ws, fn () => DB::table('commerce_api_keys')->first());
        expect($raw->key_hash)->toBe(hash('sha256', $key))
            ->and(json_encode($raw))->not->toContain(substr($key, 18));

        inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$store}/api-keys")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.key')->assertJsonMissingPath('data.0.key_hash')
            ->assertJsonPath('data.0.prefix', substr($key, 0, 17));
    });

    it('is for store managers of the workspace only, and off where the flag is off', function (): void {
        [$store] = customStore($this->owner);
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($agent['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'x', 'scopes' => ['orders:write']])->assertForbidden();
        inboxAs($agent['headers'])->postJson('/v1/commerce/custom/stores', ['name' => 'x'])->assertForbidden();

        $other = ownerWithWorkspace('Other');
        inboxAs($other['headers'])->getJson("/v1/commerce/stores/{$store}/api-keys")->assertNotFound();
        inboxAs($other['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'x', 'scopes' => ['orders:write']])->assertNotFound();

        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'x', 'scopes' => ['admin']])->assertUnprocessable();

        config(['trik.features.commerce_custom' => 'none']);
        inboxAs($this->owner['headers'])->postJson('/v1/commerce/custom/stores', ['name' => 'x'])->assertNotFound();
    });

    it('rotates with an overlap, revokes at once, and refuses malformed, unknown and forged keys', function (): void {
        [$store, $old] = customStore($this->owner);
        $id = inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$store}/api-keys")->json('data.0.id');
        $rotated = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$id}/rotate")->assertCreated();
        [$new, $newId] = [$rotated->json('data.key'), $rotated->json('data.id')];

        storeApi($old, 'GET', 'ping')->assertOk()->assertJsonPath('data.store.id', $store); // still works for 24 hours
        storeApi($new, 'GET', 'ping')->assertOk();
        // rotating the old key again makes another key but never extends the old one's 24 hours
        $this->travel(20)->hours();
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$id}/rotate")->assertCreated();
        $this->travel(5)->hours();
        storeApi($old, 'GET', 'ping')->assertUnauthorized()->assertJsonPath('code', 'invalid-api-key');

        inboxAs($this->owner['headers'])->deleteJson("/v1/commerce/stores/{$store}/api-keys/{$newId}")->assertNoContent();
        storeApi($new, 'GET', 'ping')->assertUnauthorized();

        storeApi('nope', 'GET', 'ping')->assertUnauthorized();
        storeApi('trk_live_00000000_'.Str::random(40), 'GET', 'ping')->assertUnauthorized();
        app('auth')->forgetGuards();
        $this->flushHeaders()->getJson('/v1/store-api/ping')->assertUnauthorized();
    });

    it('lets a key be rotated at the limit: a replaced key in its last 24 hours does not count (#564 review)', function (): void {
        config(['commerce.store_api.keys_per_store' => 3]);
        [$store] = customStore($this->owner);
        $create = fn () => inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'k', 'scopes' => ['orders:write']]);
        $create()->assertCreated();
        $create()->assertCreated();
        $create()->assertConflict()->assertJsonPath('code', 'key-limit');

        // at the limit, rotating still works: the replaced key stays out of the count
        $ids = inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$store}/api-keys")->json('data.*.id');
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$ids[0]}/rotate")->assertCreated();
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$ids[1]}/rotate")->assertCreated();
        $create()->assertConflict()->assertJsonPath('code', 'key-limit'); // three active keys again

        // but rotations can't pile keys up: active and replaced keys together stay under twice the limit
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$ids[2]}/rotate")->assertCreated(); // 3 active + 3 replaced
        $newest = inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$store}/api-keys")->json('data.0.id');
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$newest}/rotate")->assertConflict()->assertJsonPath('code', 'key-limit');

        // once the replaced keys' 24 hours are over, they no longer count at all
        $this->travel(25)->hours();
        inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys/{$newest}/rotate")->assertCreated();
    });

    it('slows down an address that keeps guessing keys', function (): void {
        config(['commerce.store_api.failures_per_minute' => 3]);
        foreach (range(1, 3) as $i) {
            storeApi('trk_live_00000000_'.Str::random(40), 'GET', 'ping')->assertUnauthorized();
        }
        storeApi('trk_live_00000000_'.Str::random(40), 'GET', 'ping')->assertStatus(429)->assertHeader('Retry-After');
    });
});

describe('orders', function (): void {
    it('records a pushed order once per Idempotency-Key and updates it on a later push', function (): void {
        [, $key] = customStore($this->owner);

        storeApi($key, 'POST', 'orders', apiOrder())->assertStatus(400)->assertJsonPath('code', 'idempotency-key-missing');
        $order = apiOrder(); // one body: apiOrder()'s updated_at moves with the clock, a retry must send the same bytes
        $first = storeApi($key, 'POST', 'orders', $order, ['Idempotency-Key' => 'push-1'])->assertCreated()
            ->assertJsonPath('data.external_id', 'A-1001')->assertJsonPath('data.number', '1001')->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.result', 'recorded');
        storeApi($key, 'POST', 'orders', $order, ['Idempotency-Key' => 'push-1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));
        storeApi($key, 'POST', 'orders', apiOrder(['number' => '9']), ['Idempotency-Key' => 'push-1'])->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');

        storeApi($key, 'POST', 'orders', apiOrder(['status' => 'cancelled', 'updated_at' => now()->toIso8601String()]), ['Idempotency-Key' => 'push-2'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        storeApi($key, 'POST', 'orders', apiOrder(['updated_at' => now()->subHour()->toIso8601String()]), ['Idempotency-Key' => 'push-3'])->assertOk()
            ->assertJsonPath('data.result', 'stale')->assertJsonPath('data.status', 'cancelled');

        storeApi($key, 'GET', 'orders/A-1001')->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.total', 101000);
        storeApi($key, 'GET', 'orders/nope')->assertNotFound();

        inWs($this->ws, function (): void {
            $order = Order::query()->sole();
            expect($order->source->value)->toBe('custom')
                ->and($order->customer_phone)->toBe('201012345678')
                ->and($order->address['governorate'] ?? null)->toBe('GZ');
        });
    });

    it('refuses an order push once the workspace spent its idempotency budget, before it runs', function (): void {
        config(['trik.idempotency.budget.workspace_bytes_per_window' => 600]);
        [, $key] = customStore($this->owner);
        $order = apiOrder();
        storeApi($key, 'POST', 'orders', $order, ['Idempotency-Key' => 'b-1'])->assertCreated();
        storeApi($key, 'POST', 'orders', $order, ['Idempotency-Key' => 'b-1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        storeApi($key, 'POST', 'orders', apiOrder(['external_id' => 'A-2']), ['Idempotency-Key' => 'b-2'])->assertStatus(429)
            ->assertJsonPath('code', 'idempotency-budget-exceeded')->assertHeader('Retry-After');
        inWs($this->ws, fn () => expect(Order::query()->count())->toBe(1));
    });

    it('refuses unknown fields, bad orders and keys without the scope', function (): void {
        [, $key] = customStore($this->owner);
        storeApi($key, 'POST', 'orders', apiOrder(['workspace_id' => (string) Str::uuid()]), ['Idempotency-Key' => 'k1'])->assertUnprocessable();
        storeApi($key, 'POST', 'orders', apiOrder(['items' => []]), ['Idempotency-Key' => 'k2'])->assertUnprocessable();
        storeApi($key, 'POST', 'orders', apiOrder(['customer' => ['phone' => 'call me']]), ['Idempotency-Key' => 'k3'])->assertUnprocessable()->assertJsonPath('code', 'invalid-order');
        storeApi($key, 'POST', 'orders', apiOrder(['status' => 'confirmed']), ['Idempotency-Key' => 'k4'])->assertUnprocessable(); // Trik confirms, not the store

        [, $readOnly] = customStore($this->owner, ['orders:read']);
        storeApi($readOnly, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'k5'])->assertForbidden()->assertJsonPath('code', 'insufficient-scope');
        storeApi($readOnly, 'POST', 'products', ['products' => [['external_id' => '1', 'title' => 'x']]])->assertForbidden();
    });

    it("never shows another store's or workspace's orders", function (): void {
        [, $key] = customStore($this->owner);
        storeApi($key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated();

        [, $sameWorkspace] = customStore($this->owner);
        storeApi($sameWorkspace, 'GET', 'orders/A-1001')->assertNotFound();

        $other = ownerWithWorkspace('Other');
        [, $otherKey] = customStore($other);
        storeApi($otherKey, 'GET', 'orders/A-1001')->assertNotFound();
        storeApi($otherKey, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated(); // keys are per store
        expect(inWs($other['workspace'], fn () => Order::query()->count()))->toBe(1)
            ->and(inWs($this->ws, fn () => Order::query()->count()))->toBe(1);
    });

    it('limits requests per key, and is off where the flag is off', function (): void {
        [, $key] = customStore($this->owner);
        config(['commerce.store_api.requests_per_minute' => 2]);
        storeApi($key, 'GET', 'ping')->assertOk();
        storeApi($key, 'GET', 'ping')->assertOk();
        storeApi($key, 'GET', 'ping')->assertStatus(429)->assertJsonPath('code', 'rate-limited');

        config(['trik.features.commerce_custom' => 'none']);
        storeApi($key, 'GET', 'ping')->assertNotFound();
    });
});

describe('catalog', function (): void {
    it('upserts products, customers and carts in batches, newest version wins', function (): void {
        [$store, $key] = customStore($this->owner);
        $at = now()->subMinute()->toIso8601String();

        storeApi($key, 'POST', 'products', ['products' => [
            ['external_id' => 'P1', 'title' => 'Linen dress', 'price' => 47500, 'stock' => 3, 'updated_at' => $at, 'variants' => [['external_id' => 'V1', 'title' => 'M', 'price' => 47500]]],
            ['external_id' => 'P2', 'title' => 'Scarf', 'price' => 12000, 'updated_at' => $at],
        ]])->assertOk()->assertJsonPath('data', ['received' => 2, 'applied' => 2, 'stale' => 0]);
        storeApi($key, 'POST', 'products', ['products' => [['external_id' => 'P1', 'title' => 'Old title', 'updated_at' => now()->subDay()->toIso8601String()]]])
            ->assertOk()->assertJsonPath('data.stale', 1);
        storeApi($key, 'POST', 'customers', ['customers' => [['external_id' => 'C1', 'phone' => '+20 101 234 5678', 'name' => 'Mona', 'orders_count' => 3]]])->assertOk()->assertJsonPath('data.applied', 1);
        storeApi($key, 'POST', 'carts', ['carts' => [['external_id' => 'cart-1', 'phone' => '01012345678', 'total' => 47500, 'items' => [['title' => 'Linen dress', 'quantity' => 1]], 'recovery_url' => 'https://shop.example/cart/1']]])
            ->assertOk()->assertJsonPath('data.applied', 1);
        storeApi($key, 'POST', 'products', ['products' => array_fill(0, 101, ['external_id' => 'x', 'title' => 'x'])])->assertUnprocessable();

        inWs($this->ws, function (): void {
            expect(DB::table('commerce_products')->where('external_id', 'P1')->value('title'))->toBe('Linen dress')
                ->and(DB::table('commerce_customers')->value('phone'))->toBe('201012345678')
                ->and(DB::table('commerce_carts')->value('status'))->toBe('open');
        });
        inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()
            ->assertJsonPath('data.0.counts', ['products' => 2, 'customers' => 1, 'open_carts' => 1]);
    });
});
