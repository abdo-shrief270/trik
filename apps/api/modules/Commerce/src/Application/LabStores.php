<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use App\Support\Cache\Durable;
use Illuminate\Support\Str;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/**
 * System Lab stores (ADR 0014), for the Platform module. Call inside the sandbox workspace's tenant context.
 * Lab stores are real rows, fenced from the outside world: Shopify ones have a `trik-lab-*` domain the Shopify client
 * refuses, EasyOrders ones are answered from what the Lab sent, and their write-backs are recorded here, never sent.
 * The orders and write-backs are kept on the durable store (#361): a cache eviction or restart would fail Lab checks
 * spuriously. They are small: one order per scenario run, at most 200 write-backs per workspace.
 */
final class LabStores
{
    private const int KEEP_DAYS = 7;

    /** @return array{id: string, platform: string, domain: string, hook: string|null} */
    public function create(Platform $platform, string $userId): array
    {
        $hook = $platform === Platform::EasyOrders ? Str::random(48) : null;
        $store = Store::query()->create([
            'platform' => $platform,
            'shop_domain' => $platform === Platform::Shopify ? ShopDomain::lab()->value : (string) Str::uuid(),
            'name' => $platform === Platform::Shopify ? 'Lab Shopify store' : 'Lab EasyOrders store',
            'access_token' => 'lab-'.Str::random(24),
            'scopes' => $platform === Platform::Shopify ? 'read_orders,write_orders' : (string) config('commerce.easyorders.permissions'),
            'status' => StoreStatus::Active,
            'installed_by' => $userId,
            'installed_at' => now(),
            'webhook_token_hash' => $hook !== null ? hash('sha256', $hook) : null,
            'backfill' => ['status' => 'unsupported'],
        ]);

        return ['id' => $store->id, 'platform' => $platform->value, 'domain' => $store->shop_domain, 'hook' => $hook];
    }

    /**
     * The order the Lab is about to announce: EasyOrders' webhook only says "order X changed", and Trik then fetches
     * X (EasyOrdersClient answers lab stores from here).
     *
     * @param  array<string, mixed>  $order
     */
    public function putEasyOrdersOrder(string $storeId, array $order): void
    {
        Durable::store()->put("lab:eo-order:{$storeId}:".(string) ($order['id'] ?? ''), $order, now()->addDays(self::KEEP_DAYS));
    }

    /** @return array<string, mixed>|null */
    public function easyOrdersOrder(string $storeId, string $orderId): ?array
    {
        $order = Durable::store()->get("lab:eo-order:{$storeId}:{$orderId}");

        return is_array($order) ? $order : null;
    }

    /** What would have been written back to the store (status or address), for the Lab's trace. */
    public function recordWriteBack(string $workspaceId, string $orderId, string $source, string $what, ?string $status): void
    {
        $key = "lab:write-backs:{$workspaceId}";
        $list = Durable::store()->get($key, []);
        $list[] = ['order_id' => $orderId, 'source' => $source, 'what' => $what, 'status' => $status, 'at' => now()->toIso8601String()];
        Durable::store()->put($key, array_slice($list, -200), now()->addDays(self::KEEP_DAYS));
    }

    /** @return list<array{order_id: string, source: string, what: string, status: string|null, at: string}> */
    public function writeBacks(string $workspaceId, ?string $orderId = null): array
    {
        $list = Durable::store()->get("lab:write-backs:{$workspaceId}", []);

        return array_values(array_filter($list, fn (array $w): bool => $orderId === null || $w['order_id'] === $orderId));
    }

    /** @return array{stored_at: string, processed_at: string|null, outcome: string|null, attempts: int, last_error: string|null}|null */
    public function delivery(string $storeId, string $deliveryId): ?array
    {
        $e = StoreWebhookEvent::query()->where('store_id', $storeId)->where('delivery_id', $deliveryId)->first();

        return $e === null ? null : [
            'stored_at' => $e->created_at->toIso8601String(),
            'processed_at' => $e->processed_at?->toIso8601String(),
            'outcome' => $e->outcome,
            'attempts' => (int) $e->attempts,
            'last_error' => $e->last_error,
        ];
    }
}
