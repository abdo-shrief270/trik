<?php

declare(strict_types=1);

/* Helpers shared by the store API and outbound webhook tests (required, not a test file). */

use Illuminate\Testing\TestResponse;

/** A custom store and a key with the given scopes: [store id, key]. */
function customStore(array $owner, array $scopes = ['orders:write', 'orders:read', 'products:write', 'customers:write', 'carts:write']): array
{
    $store = inboxAs($owner['headers'])->postJson('/v1/commerce/custom/stores', ['name' => 'My shop'])->assertCreated()->json('data.id');
    $key = inboxAs($owner['headers'])->postJson("/v1/commerce/stores/{$store}/api-keys", ['name' => 'Checkout', 'scopes' => $scopes])->assertCreated()->json('data.key');

    return [$store, $key];
}

function storeApi(string $key, string $method, string $path, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$key, ...$headers])->json($method, '/v1/store-api/'.$path, $body);
}

function apiOrder(array $overrides = []): array
{
    return array_replace([
        'external_id' => 'A-1001', 'number' => '1001', 'customer' => ['phone' => '01012345678', 'name' => 'Mona Adel'],
        'address' => ['line' => '12 شارع التحرير، الدقي', 'governorate' => 'GZ'],
        'items' => [['title' => 'Linen dress', 'quantity' => 2, 'unit_price' => 47500, 'sku' => 'LD-01']],
        'shipping' => 6000, 'payment_method' => 'cod', 'updated_at' => now()->subMinute()->toIso8601String(),
    ], $overrides);
}
