<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StorePages;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\OrderScope;

/** The calling store for the store pages (StorePages module), inside its workspace. */
final class ConnectedStores
{
    /** A cart somebody is still filling isn't left behind: as Automations' abandoned-cart rule. */
    private const int LEFT_AFTER_MINUTES = 15;

    /** The feature flag of the store's connector, or false when the store isn't connected (any more). */
    public function feature(string $storeId): string|false|null
    {
        $store = Store::query()->whereKey($storeId)->where('status', StoreStatus::Active)->first(['id', 'platform']);

        return $store === null ? false : $store->platform->feature();
    }

    public function find(string $storeId): ?ConnectedStore
    {
        $store = Store::query()->whereKey($storeId)->where('status', StoreStatus::Active)->first();
        if ($store === null) {
            return null;
        }
        [$tag, $cancel] = match ($store->platform) {
            Platform::Shopify => ['tag_orders', 'cancel_in_store'],
            Platform::WooCommerce, Platform::EasyOrders => ['write_status', null], // one switch: confirmed and cancelled together
            default => [null, null],
        };
        $tested = $store->config['pages_tested_at'] ?? null;

        return new ConnectedStore($store->id, $store->platform->value, $store->platform->feature(), $store->name, $store->status->value,
            $store->last_webhook_at ?? $store->last_sync_at, $store->last_error, $tag, $cancel, $store->effectiveSettings(),
            is_string($tested) ? $tested : null, self::scope($store));
    }

    /**
     * Changes what Trik writes back to the store; keys the platform doesn't have are ignored. Call inside a transaction.
     *
     * @param  array<string, bool>  $settings
     */
    public function updateSettings(string $storeId, array $settings): void
    {
        $store = Store::query()->lockForUpdate()->findOrFail($storeId);
        $store->update(['settings' => [...$store->effectiveSettings(), ...array_intersect_key($settings, $store->settingDefaults())]]);
    }

    /** Somebody sent themselves a test from the store's page: the last step of its set-up. */
    public function markTested(string $storeId): void
    {
        DB::transaction(function () use ($storeId): void {
            $store = Store::query()->lockForUpdate()->findOrFail($storeId);
            $store->update(['config' => [...($store->config ?? []), 'pages_tested_at' => now()->toIso8601String()]]);
        });
    }

    /** The key Orders keeps for each of the store's own order ids (a WooCommerce id is only unique within its shop). */
    public function orderKey(string $storeId, string $externalId): string
    {
        return $this->orderKeys($storeId, [$externalId])[$externalId];
    }

    /**
     * @param  list<string>  $externalIds  as the store writes them
     * @return array<array-key, string> the store's id => Orders' form of it
     */
    public function orderKeys(string $storeId, array $externalIds): array
    {
        $store = Store::query()->findOrFail($storeId);

        return array_combine($externalIds, array_map(fn (string $id): string => $store->orderKey($id), $externalIds));
    }

    /** The store's own id back from Orders' form of it. */
    public static function storeOrderId(string $orderKey): string
    {
        return Store::storeOrderId($orderKey);
    }

    /**
     * Carts since $from that somebody stopped filling (still open, or ordered later than LEFT_AFTER_MINUTES after they
     * began), and how many of them came back and ordered. Null for a store that never sent a cart.
     *
     * @return array{left: int, recovered: int}|null
     */
    public function carts(string $storeId, DateTimeInterface $from): ?array
    {
        if (! DB::table('commerce_carts')->where('store_id', $storeId)->exists()) {
            return null;
        }
        $row = DB::selectOne(<<<'SQL'
            select count(*) filter (where status = 'open' and source_updated_at <= now() - make_interval(mins => ?)) as open,
                   count(*) filter (where status <> 'open' and completed_at > created_at + make_interval(mins => ?)) as recovered
              from commerce_carts where store_id = ?::uuid and created_at >= ?::timestamptz
            SQL, [self::LEFT_AFTER_MINUTES, self::LEFT_AFTER_MINUTES, $storeId, $from->format(DATE_ATOM)]);
        $r = $row === null ? [] : get_object_vars($row);
        $recovered = (int) ($r['recovered'] ?? 0);

        return ['left' => (int) ($r['open'] ?? 0) + $recovered, 'recovered' => $recovered];
    }

    /** The store's own orders: those it sent (commerce_order_versions), never another store's of the same workspace. */
    private static function scope(Store $store): OrderScope
    {
        return new OrderScope($store->platform->value, 'select v.external_id from commerce_order_versions v where v.store_id = ?::uuid', [$store->id]);
    }
}
