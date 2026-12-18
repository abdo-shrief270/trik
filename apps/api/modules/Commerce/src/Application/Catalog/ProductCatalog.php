<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use Illuminate\Support\Facades\DB;

/**
 * The workspace's products from its connected stores, for other modules (order editing, upsell suggestions in
 * confirmation). Read-only; call inside the workspace.
 */
final class ProductCatalog
{
    /**
     * Active products by id, in the order asked (product cards in the inbox, #66). Unknown, inactive or another
     * workspace's ids are left out.
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, store_id: string, external_id: string, title: string, sku: string|null, price: int|null, currency: string|null, stock: int|null, image_url: string|null, url: string|null}>
     */
    public function find(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (string $id): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1)));
        if ($ids === []) {
            return [];
        }
        $rows = [];
        foreach (DB::table('commerce_products')->where('status', 'active')->whereIn('id', $ids)->get(['id', 'store_id', 'external_id', 'title', 'sku', 'price', 'currency', 'stock', 'image_url', 'url']) as $r) {
            $rows[(string) $r->id] = self::row($r);
        }

        return array_values(array_filter(array_map(fn (string $id): ?array => $rows[$id] ?? null, $ids)));
    }

    /**
     * Active products, by title, matching the query (title or SKU) when given.
     *
     * @return list<array{id: string, store_id: string, external_id: string, title: string, sku: string|null, price: int|null, currency: string|null, stock: int|null, image_url: string|null, url: string|null}>
     */
    public function search(?string $query = null, int $limit = 20): array
    {
        $q = DB::table('commerce_products')->where('status', 'active')->orderBy('title')->limit(max(1, min($limit, 100)));
        if ($query !== null && trim($query) !== '') {
            $like = '%'.addcslashes(trim($query), '%_\\').'%';
            $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('sku', 'ilike', $like));
        }

        return array_values($q->get(['id', 'store_id', 'external_id', 'title', 'sku', 'price', 'currency', 'stock', 'image_url', 'url'])
            ->map(fn (\stdClass $r): array => self::row($r))->all());
    }

    /** @return array{id: string, store_id: string, external_id: string, title: string, sku: string|null, price: int|null, currency: string|null, stock: int|null, image_url: string|null, url: string|null} */
    private static function row(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'store_id' => (string) $r->store_id, 'external_id' => (string) $r->external_id, 'title' => (string) $r->title,
            'sku' => $r->sku === null ? null : (string) $r->sku, 'price' => $r->price === null ? null : (int) $r->price,
            'currency' => $r->currency === null ? null : (string) $r->currency, 'stock' => $r->stock === null ? null : (int) $r->stock,
            'image_url' => $r->image_url === null ? null : (string) $r->image_url, 'url' => $r->url === null ? null : (string) $r->url,
        ];
    }
}
