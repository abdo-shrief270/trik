<?php

declare(strict_types=1);

/* Helpers shared by the store pages tests (required, not a test file). */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Commerce\Application\ImportStoreOrder;
use Modules\Commerce\Application\Shopify\MappedOrder;
use Modules\Commerce\Application\StoreApi\StoreApiKeys;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\OrderSource;

/** A connected WooCommerce store and a key for its pages: [store, key]. */
function pagesStore(string $ws, string $domain = 'beit.example', array $scopes = ['pages:read', 'pages:write'], Platform $platform = Platform::WooCommerce): array
{
    return inWs($ws, function () use ($domain, $scopes, $platform): array {
        $store = Store::query()->create(['platform' => $platform, 'shop_domain' => $domain, 'name' => 'Beit El Otn', 'scopes' => 'read_write', 'status' => StoreStatus::Active,
            'installed_at' => now(), 'backfill' => ['status' => 'done'], 'config' => ['url' => 'https://'.$domain]]);
        [, $key] = app(StoreApiKeys::class)->create($store, 'WordPress plugin', $scopes, null);

        return [$store, $key];
    });
}

/** An order as the store's webhook brings it; the store's own id in, Trik's order id out. */
function storeOrder(string $ws, Store $store, string $externalId, string $phone = '01012345678', string $payment = 'cod', int $price = 43000, string $name = 'Mona Ahmed', ?DateTimeInterface $placedAt = null): string
{
    return inWs($ws, function () use ($store, $externalId, $phone, $payment, $price, $name, $placedAt): string {
        $key = $store->orderKey($externalId);
        app(ImportStoreOrder::class)->handle($store->id, new MappedOrder(new OrderInput(
            OrderSource::from($store->platform->value), $key, '#'.$externalId, $phone, $name, new Address(raw: '12 شارع التحرير، الدقي، الجيزة'),
            [new OrderItemInput('طقم ملايات قطن', 1, $price, 'SHEET-1')], $placedAt ?? now(), shipping: 5000, paymentMethod: $payment), $key, new DateTimeImmutable));

        return app(OrderReader::class)->findByExternal($store->platform->value, $key)->id;
    });
}

function storePages(string $key, string $method, string $path, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$key, ...$headers])->json($method, '/v1/store-pages/'.$path, $body);
}

function sendAgainKey(): array
{
    return ['Idempotency-Key' => (string) Str::uuid()];
}

/** @return object|null the newest row of the workspace's audit log for this action */
function auditRow(string $ws, string $action): ?object
{
    return inWs($ws, fn () => DB::connection(config('database.default'))->table('workspaces_audit_events')->where('action', $action)->orderByDesc('created_at')->first());
}
