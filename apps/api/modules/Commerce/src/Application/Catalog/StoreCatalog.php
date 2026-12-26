<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Products, customers and carts from any connector (Shopify webhooks, WooCommerce, the store API), one set-based
 * upsert per batch. Versioned like orders: a row only changes when the store's updated_at is newer than the one
 * applied, so a late or replayed delivery never rolls it back. Must run inside the store's workspace.
 */
final class StoreCatalog
{
    /**
     * @param  list<ProductInput>  $products
     * @return array{applied: int, stale: int}
     */
    public function products(Store $store, array $products): array
    {
        $rows = [];
        foreach (self::newest($products) as $p) {
            $rows[] = [
                'external_id' => mb_substr($p->externalId, 0, 64), 'title' => mb_substr($p->title, 0, 500), 'status' => $p->status,
                'sku' => $p->sku === null ? null : mb_substr($p->sku, 0, 100), 'price' => $p->price, 'currency' => $p->currency,
                'stock' => $p->stock, 'image_url' => $p->imageUrl, 'url' => $p->url,
                'variants' => json_encode(array_slice($p->variants, 0, 100), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'source_updated_at' => $p->updatedAt,
            ];
        }

        return $this->upsert('commerce_products', $store, $rows, ['title', 'status', 'sku', 'price', 'currency', 'stock', 'image_url', 'url', 'variants'], ['variants' => 'jsonb']);
    }

    /**
     * What the last delivery said of a product's variants: Shopify's webhook gives a number, not whether it is counted.
     *
     * @return array<string, array{stock: int|null, tracked: bool|null}> by variant id
     */
    public function variantStock(Store $store, string $externalId): array
    {
        $variants = json_decode((string) DB::table('commerce_products')->where('store_id', $store->id)->where('external_id', $externalId)->value('variants'), true);
        $out = [];
        foreach (is_array($variants) ? $variants : [] as $v) {
            if (is_array($v) && is_scalar($v['external_id'] ?? null)) {
                $out[(string) $v['external_id']] = ['stock' => is_int($v['stock'] ?? null) ? $v['stock'] : null, 'tracked' => is_bool($v['tracked'] ?? null) ? $v['tracked'] : null];
            }
        }

        return $out;
    }

    /**
     * @param  list<CustomerInput>  $customers
     * @return array{applied: int, stale: int}
     */
    public function customers(Store $store, array $customers): array
    {
        $rows = [];
        foreach (self::newest($customers) as $c) {
            $rows[] = [
                'external_id' => mb_substr($c->externalId, 0, 64), 'phone' => $c->phone, 'name' => $c->name === null ? null : mb_substr($c->name, 0, 255),
                'email' => $c->email === null ? null : mb_substr($c->email, 0, 255), 'orders_count' => $c->ordersCount, 'total_spent' => $c->totalSpent,
                'accepts_marketing' => $c->acceptsMarketing, 'source_updated_at' => $c->updatedAt,
            ];
        }

        return $this->upsert('commerce_customers', $store, $rows, ['phone', 'name', 'email', 'orders_count', 'total_spent', 'accepts_marketing'], ['accepts_marketing' => 'boolean']);
    }

    /**
     * @param  list<CartInput>  $carts
     * @return array{applied: int, stale: int}
     */
    public function carts(Store $store, array $carts): array
    {
        $rows = [];
        foreach (self::newest($carts) as $c) {
            $rows[] = [
                'external_id' => mb_substr($c->externalId, 0, 128), 'phone' => $c->phone, 'name' => $c->name === null ? null : mb_substr($c->name, 0, 255),
                'email' => $c->email === null ? null : mb_substr($c->email, 0, 255), 'currency' => $c->currency, 'total' => $c->total,
                'items' => json_encode(array_slice($c->items, 0, 100), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'recovery_url' => $c->recoveryUrl, 'status' => $c->completed ? 'completed' : 'open',
                'completed_at' => $c->completed ? $c->updatedAt : null, 'source_updated_at' => $c->updatedAt,
            ];
        }

        return $this->upsert('commerce_carts', $store, $rows, ['phone', 'name', 'email', 'currency', 'total', 'items', 'recovery_url', 'status', 'completed_at'], ['items' => 'jsonb']);
    }

    /** An order arrived for these carts / checkouts (Shopify's checkout_token): they are no longer abandoned. */
    public function completeCarts(Store $store, string $externalId): void
    {
        DB::table('commerce_carts')->where('store_id', $store->id)->where('external_id', $externalId)->where('status', 'open')
            ->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @template T of ProductInput|CustomerInput|CartInput
     *
     * @param  list<T>  $items
     * @return list<T> one per external id, the newest (Postgres refuses to update a row twice in one statement)
     */
    private static function newest(array $items): array
    {
        $by = [];
        foreach ($items as $item) {
            if (! isset($by[$item->externalId]) || $item->updatedAt > $by[$item->externalId]->updatedAt) {
                $by[$item->externalId] = $item;
            }
        }

        return array_values($by);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $update
     * @param  array<string, string>  $casts
     * @return array{applied: int, stale: int}
     */
    private function upsert(string $table, Store $store, array $rows, array $update, array $casts = []): array
    {
        if ($rows === []) {
            return ['applied' => 0, 'stale' => 0];
        }

        $columns = ['id', 'workspace_id', 'store_id', ...array_keys($rows[0]), 'created_at', 'updated_at'];
        $values = [];
        $bindings = [];
        foreach ($rows as $row) {
            $row = ['id' => (string) Str::uuid7(), 'workspace_id' => $store->workspace_id, 'store_id' => $store->id, ...$row, 'created_at' => now(), 'updated_at' => now()];
            $values[] = '('.implode(', ', array_map(fn (string $c): string => isset($casts[$c]) ? "?::{$casts[$c]}" : '?', $columns)).')';
            foreach ($columns as $c) {
                $v = $row[$c];
                $bindings[] = $v instanceof DateTimeImmutable ? $v->format('Y-m-d H:i:s.uP') : (is_bool($v) ? ($v ? 'true' : 'false') : $v);
            }
        }

        $set = implode(', ', array_map(fn (string $c): string => "{$c} = excluded.{$c}", [...$update, 'source_updated_at', 'updated_at']));
        $sql = 'insert into '.$table.' ('.implode(', ', $columns).') values '.implode(', ', $values)
            ." on conflict (store_id, external_id) do update set {$set} where {$table}.source_updated_at < excluded.source_updated_at returning id";

        $applied = count(DB::select($sql, $bindings));

        return ['applied' => $applied, 'stale' => count($rows) - $applied];
    }
}
