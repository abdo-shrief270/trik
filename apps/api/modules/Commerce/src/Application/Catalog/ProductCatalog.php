<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * The workspace's products, from its connected stores and its built-in catalogue (#119), for other modules (order
 * editing, upsell suggestions, product cards and lists, the in-chat cart). Read-only; call inside the workspace.
 *
 * A row: `source` store | builtin (`store_id` null for built-in products), money in minor units, `stock` null when the
 * product's stock isn't tracked, `variants` [{id, title, sku, price, stock}] (a variant's price null means the product's).
 * A store's product kept without its currency is in the workspace's, as in a cart.
 *
 * @phpstan-type Variant array{id: string, title: string, sku: string|null, price: int|null, stock: int|null}
 * @phpstan-type Row array{id: string, source: string, store_id: string|null, external_id: string, title: string, description: string|null, status: string, sku: string|null, price: int|null, currency: string, stock: int|null, weight_grams: int|null, image_url: string|null, media_id: string|null, url: string|null, variants: list<Variant>}
 */
final class ProductCatalog
{
    private const COLUMNS = ['id', 'source', 'store_id', 'external_id', 'title', 'description', 'status', 'sku', 'price', 'stock', 'weight_grams', 'image_url', 'media_id', 'url', 'variants'];

    /** @return list<string|Expression> */
    private static function columns(): array
    {
        return [...self::COLUMNS, DB::raw('coalesce(currency, (select w.currency from workspaces w where w.id = commerce_products.workspace_id)) as currency')];
    }

    /**
     * Active products by id, in the order asked (product cards in the inbox, #66). Unknown, inactive or another
     * workspace's ids are left out.
     *
     * @param  list<string>  $ids
     * @return list<Row>
     */
    public function find(array $ids): array
    {
        $ids = self::uuids($ids);
        if ($ids === []) {
            return [];
        }
        $rows = [];
        foreach (DB::table('commerce_products')->where('status', 'active')->whereIn('id', $ids)->get(self::columns()) as $r) {
            $rows[(string) $r->id] = self::row($r);
        }

        return array_values(array_filter(array_map(fn (string $id): ?array => $rows[$id] ?? null, $ids)));
    }

    /** Is there anything to choose from? */
    public function hasProducts(): bool
    {
        return DB::table('commerce_products')->where('status', 'active')->exists();
    }

    /**
     * Active products, by title, matching the query (title or SKU) when given.
     *
     * @return list<Row>
     */
    public function search(?string $query = null, int $limit = 20): array
    {
        $q = DB::table('commerce_products')->where('status', 'active')->orderBy('title')->limit(max(1, min($limit, 100)));
        if ($query !== null && trim($query) !== '') {
            $like = '%'.addcslashes(trim($query), '%_\\').'%';
            $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('sku', 'ilike', $like));
        }

        return array_values($q->get(self::columns())->map(fn (\stdClass $r): array => self::row($r))->all());
    }

    /**
     * A collection's active products in its order (#213), or null when the workspace has no such collection.
     *
     * @return list<Row>|null
     */
    public function collection(string $collectionId): ?array
    {
        if (self::uuids([$collectionId]) === [] || ! DB::table('commerce_collections')->where('id', $collectionId)->exists()) {
            return null;
        }
        $ids = DB::table('commerce_collection_products')->where('collection_id', $collectionId)->orderBy('position')->pluck('product_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return $this->find(array_values($ids));
    }

    /**
     * In-stock products to offer instead of one that is out of stock (#219): first from the collections it is in, then
     * products whose title shares its first word. Never the product itself, never one out of stock.
     *
     * @return list<Row>
     */
    public function alternatives(string $productId, int $limit = 3): array
    {
        $limit = max(1, min($limit, 10));
        $title = self::uuids([$productId]) === [] ? null : DB::table('commerce_products')->where('id', $productId)->value('title');
        if (! is_string($title)) {
            return [];
        }
        $inStock = fn ($q) => $q->where('status', 'active')->where('id', '<>', $productId)->where(fn ($w) => $w->whereNull('stock')->orWhere('stock', '>', 0));

        $sameCollection = DB::table('commerce_products')->tap($inStock)
            ->whereIn('id', DB::table('commerce_collection_products as a')
                ->join('commerce_collection_products as b', 'a.collection_id', '=', 'b.collection_id')
                ->where('b.product_id', $productId)->select('a.product_id'))
            ->orderBy('title')->limit($limit)->get(self::columns())->map(fn (\stdClass $r): array => self::row($r))->all();

        $out = array_values($sameCollection);
        $word = trim((string) (preg_split('/\s+/u', trim($title))[0] ?? ''));
        if (count($out) < $limit && mb_strlen($word) >= 3) {
            $seen = array_column($out, 'id');
            $like = addcslashes($word, '%_\\').'%';
            foreach (DB::table('commerce_products')->tap($inStock)->where('title', 'ilike', $like)->whereNotIn('id', $seen === [] ? ['00000000-0000-0000-0000-000000000000'] : $seen)
                ->orderBy('title')->limit($limit - count($out))->get(self::columns()) as $r) {
                $out[] = self::row($r);
            }
        }

        return array_values(array_filter($out, fn (array $p): bool => self::stockOf($p, null) !== 0));
    }

    /**
     * Active products matching these SKUs (a product's own or one of its variants'), case-insensitively: how order items,
     * which keep only a SKU, map back to the catalogue (re-order #218, the stock check #199). Built-in products win over
     * store ones when both have the SKU.
     *
     * @param  list<string>  $skus
     * @return array<string, array{product: Row, variant_id: string|null}> by lower-case SKU
     */
    public function bySkus(array $skus): array
    {
        $skus = array_values(array_unique(array_filter(array_map(fn (string $s): string => mb_strtolower(trim($s)), $skus), fn (string $s): bool => $s !== '' && mb_strlen($s) <= 100)));
        if ($skus === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($skus), '?'));
        $rows = DB::table('commerce_products')->where('status', 'active')
            ->where(fn ($w) => $w->whereRaw("lower(sku) in ({$placeholders})", $skus)
                ->orWhereRaw("exists (select 1 from jsonb_array_elements(variants) v where lower(v->>'sku') in ({$placeholders}))", $skus))
            ->orderByRaw("case when source = 'builtin' then 0 else 1 end")->orderBy('id')->limit(500)->get(self::columns());

        $out = [];
        foreach ($rows as $r) {
            $p = self::row($r);
            foreach ($p['variants'] as $v) {
                $k = $v['sku'] === null ? null : mb_strtolower($v['sku']);
                if ($k !== null && in_array($k, $skus, true) && ! isset($out[$k])) {
                    $out[$k] = ['product' => $p, 'variant_id' => $v['id']];
                }
            }
            $k = $p['sku'] === null ? null : mb_strtolower($p['sku']);
            if ($k !== null && in_array($k, $skus, true) && ! isset($out[$k])) {
                $out[$k] = ['product' => $p, 'variant_id' => null];
            }
        }

        return $out;
    }

    /**
     * The stock of a product, or of one of its variants: null when not tracked.
     *
     * @param  Row  $product
     */
    public static function stockOf(array $product, ?string $variantId): ?int
    {
        if ($variantId !== null) {
            foreach ($product['variants'] as $v) {
                if ($v['id'] === $variantId) {
                    return $v['stock'];
                }
            }

            return 0; // a variant that no longer exists can't be sold
        }

        return $product['stock'];
    }

    /**
     * The unit price of a product or one of its variants (the product's when the variant has none).
     *
     * @param  Row  $product
     */
    public static function priceOf(array $product, ?string $variantId): ?int
    {
        foreach ($variantId === null ? [] : $product['variants'] as $v) {
            if ($v['id'] === $variantId && $v['price'] !== null) {
                return $v['price'];
            }
        }

        return $product['price'];
    }

    /**
     * @param  Row  $product
     * @return Variant|null
     */
    public static function variant(array $product, string $variantId): ?array
    {
        foreach ($product['variants'] as $v) {
            if ($v['id'] === $variantId) {
                return $v;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function uuids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, fn (string $id): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1)));
    }

    /** @return Row */
    public static function row(\stdClass $r): array
    {
        $variants = [];
        $raw = is_string($r->variants ?? null) ? json_decode($r->variants, true) : ($r->variants ?? []);
        foreach (is_array($raw) ? $raw : [] as $v) {
            if (! is_array($v)) {
                continue;
            }
            $id = $v['external_id'] ?? $v['id'] ?? null;
            if (! is_scalar($id) || (string) $id === '') {
                continue;
            }
            $variants[] = [
                'id' => (string) $id,
                'title' => is_scalar($v['title'] ?? null) ? (string) $v['title'] : '',
                'sku' => is_scalar($v['sku'] ?? null) && (string) $v['sku'] !== '' ? (string) $v['sku'] : null,
                'price' => is_numeric($v['price'] ?? null) ? (int) $v['price'] : null,
                'stock' => is_numeric($v['stock'] ?? null) ? (int) $v['stock'] : null,
            ];
        }

        return [
            'id' => (string) $r->id, 'source' => (string) ($r->source ?? 'store'), 'store_id' => $r->store_id === null ? null : (string) $r->store_id,
            'external_id' => (string) $r->external_id, 'title' => (string) $r->title,
            'description' => ($r->description ?? null) === null ? null : (string) $r->description, 'status' => (string) ($r->status ?? 'active'),
            'sku' => $r->sku === null ? null : (string) $r->sku, 'price' => $r->price === null ? null : (int) $r->price,
            'currency' => trim((string) $r->currency), 'stock' => $r->stock === null ? null : (int) $r->stock,
            'weight_grams' => ($r->weight_grams ?? null) === null ? null : (int) $r->weight_grams,
            'image_url' => $r->image_url === null ? null : (string) $r->image_url,
            'media_id' => ($r->media_id ?? null) === null ? null : (string) $r->media_id,
            'url' => $r->url === null ? null : (string) $r->url,
            'variants' => $variants,
        ];
    }
}
