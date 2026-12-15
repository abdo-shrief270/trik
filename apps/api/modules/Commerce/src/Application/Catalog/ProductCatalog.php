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
            ->map(fn (object $r): array => [
                'id' => (string) $r->id, 'store_id' => (string) $r->store_id, 'external_id' => (string) $r->external_id, 'title' => (string) $r->title,
                'sku' => $r->sku === null ? null : (string) $r->sku, 'price' => $r->price === null ? null : (int) $r->price,
                'currency' => $r->currency === null ? null : (string) $r->currency, 'stock' => $r->stock === null ? null : (int) $r->stock,
                'image_url' => $r->image_url === null ? null : (string) $r->image_url, 'url' => $r->url === null ? null : (string) $r->url,
            ])->all());
    }
}
