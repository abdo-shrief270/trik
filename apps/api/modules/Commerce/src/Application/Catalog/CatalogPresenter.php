<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use Illuminate\Support\Facades\DB;
use Modules\Commerce\Infrastructure\Models\Collection;
use Modules\Commerce\Infrastructure\Models\Product;

/** The catalogue as the API shows it (#119): built-in and synced products alike, and collections. */
final class CatalogPresenter
{
    /**
     * @param  string  $currency  the workspace's, for a store's product kept without its own
     * @return array<string, mixed>
     */
    public static function product(Product $p, string $currency): array
    {
        $variants = array_map(fn (array $v): array => [
            'id' => (string) ($v['external_id'] ?? $v['id'] ?? ''),
            'title' => is_scalar($v['title'] ?? null) ? (string) $v['title'] : '',
            'sku' => is_scalar($v['sku'] ?? null) && (string) $v['sku'] !== '' ? (string) $v['sku'] : null,
            'price' => is_numeric($v['price'] ?? null) ? (int) $v['price'] : null,
            'stock' => is_numeric($v['stock'] ?? null) ? (int) $v['stock'] : null,
        ], $p->variants);

        return [
            'id' => $p->id,
            'source' => $p->source,
            'store_id' => $p->store_id,
            'title' => $p->title,
            'description' => $p->description,
            'status' => $p->status,
            'sku' => $p->sku,
            'price' => $p->price,
            'currency' => $p->currency ?? $currency,
            'stock' => $p->stock,
            'in_stock' => $p->stock === null || $p->stock > 0,
            'weight_grams' => $p->weight_grams,
            'image_url' => $p->image_url,
            'media_id' => $p->media_id,
            'url' => $p->url,
            'variants' => $variants,
            'editable' => $p->isBuiltIn(),
            'created_at' => $p->created_at->toIso8601String(),
            'updated_at' => $p->updated_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function collection(Collection $c): array
    {
        $ids = DB::table('commerce_collection_products')->where('collection_id', $c->id)->orderBy('position')->pluck('product_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'product_ids' => array_values($ids),
            'created_at' => $c->created_at->toIso8601String(),
            'updated_at' => $c->updated_at->toIso8601String(),
        ];
    }
}
