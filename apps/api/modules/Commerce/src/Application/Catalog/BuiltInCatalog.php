<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Commerce\Infrastructure\Models\Product;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The built-in catalogue (#119): products, variants, SKUs, prices, stock, weight and an image (an https link or a file
 * from the Media library) for sellers without an online store. Store products are read-only here: their store is the
 * source of truth (409 `product-synced`).
 *
 * Stock is changed with the product's row locked (SELECT … FOR UPDATE): a checkout taking the last unit and a seller
 * editing the stock never lose each other's change. `stock` null means not tracked (never out of stock). A product with
 * variants keeps each variant's stock, and its own is their sum (null when no variant is tracked).
 *
 * @phpstan-import-type Row from ProductCatalog
 */
final class BuiltInCatalog
{
    public const MAX_VARIANTS = 50;

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly WorkspaceLocale $locale,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'in:active,draft,archived'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[\pL\pN._\/-]+$/u'],
            'price' => [$req, 'integer', 'min:0', 'max:100000000'],
            // the workspace's currency by default (#296: Gulf workspaces sell in SAR, AED…); a cart sells in that one only
            'currency' => ['sometimes', 'string', Rule::in(WorkspaceLocale::CURRENCIES)],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'weight_grams' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2000', 'url:https'],
            'media_id' => ['sometimes', 'nullable', 'uuid'],
            'url' => ['sometimes', 'nullable', 'string', 'max:2000', 'url:https'],
            'variants' => ['sometimes', 'array', 'max:'.self::MAX_VARIANTS],
            'variants.*' => ['array:id,title,sku,price,stock'],
            'variants.*.id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'variants.*.title' => ['required', 'string', 'min:1', 'max:100'],
            'variants.*.sku' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[\pL\pN._\/-]+$/u'],
            'variants.*.price' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'variants.*.stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /** @param array<string, mixed> $data validated with rules(true) */
    public function create(array $data, ?string $actorId): Product
    {
        return self::skuTaken(fn (): Product => DB::transaction(function () use ($data, $actorId): Product {
            $id = (string) Str::uuid7();
            $product = new Product;
            $product->id = $id;
            $product->fill([
                'source' => 'builtin', 'store_id' => null, 'external_id' => $id, 'status' => 'active', 'currency' => $this->locale->get($this->tenant->require())['currency'],
                'variants' => [], 'created_by' => $actorId, 'source_updated_at' => now(),
            ]);
            $this->apply($product, $data);
            $product->save();

            return $product;
        }));
    }

    /** @param array<string, mixed> $data validated with rules(false) */
    public function update(string $id, array $data): Product
    {
        return self::skuTaken(fn (): Product => DB::transaction(function () use ($id, $data): Product {
            $product = $this->lockBuiltIn($id);
            $this->apply($product, $data);
            $product->source_updated_at = now();
            $product->save();

            return $product;
        }));
    }

    /**
     * Two saves with the same SKU at once: the unique index refuses the second (422, as the check before it would).
     *
     * @param  callable(): Product  $save
     */
    private static function skuTaken(callable $save): Product
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['sku' => ['Another product already has this SKU.']]);
        }
    }

    /** Removed from sale and from every collection; kept for the orders and carts that name it. */
    public function delete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $product = $this->lockBuiltIn($id);
            $product->status = 'deleted';
            $product->sku = null; // frees the SKU for a new product
            $product->source_updated_at = now();
            $product->save();
            DB::table('commerce_collection_products')->where('product_id', $id)->delete();
        });
    }

    /**
     * Sets or adjusts the stock of a built-in product or one of its variants (a restock, a count). `set` null stops
     * tracking it. The new stock can't go below zero (422).
     */
    public function changeStock(string $id, ?string $variantId, ?int $set, ?int $adjust, bool $setGiven): Product
    {
        return DB::transaction(function () use ($id, $variantId, $set, $adjust, $setGiven): Product {
            $product = $this->lockBuiltIn($id);
            $apply = function (?int $current) use ($set, $adjust, $setGiven): ?int {
                $next = $setGiven ? $set : ($current ?? 0) + (int) $adjust;
                if ($next !== null && $next < 0) {
                    throw Problem::invalid(['adjust' => ['The stock can\'t go below zero.']]);
                }

                return $next === null ? null : min($next, 1000000);
            };
            if ($variantId !== null) {
                $variants = $product->variants;
                $found = false;
                foreach ($variants as $i => $v) {
                    if ((string) ($v['external_id'] ?? '') === $variantId) {
                        $variants[$i]['stock'] = $apply(isset($v['stock']) && is_numeric($v['stock']) ? (int) $v['stock'] : null);
                        $found = true;
                    }
                }
                if (! $found) {
                    throw Problem::invalid(['variant_id' => ['This product has no such variant.']]);
                }
                $product->variants = array_values($variants);
                $product->stock = self::sumStock($product->variants);
            } elseif ($product->variants !== []) {
                throw Problem::invalid(['variant_id' => ['This product has variants: change the stock of one of them.']]);
            } else {
                $product->stock = $apply($product->stock);
            }
            $product->source_updated_at = now();
            $product->save();

            return $product;
        });
    }

    /**
     * Takes these quantities out of stock, all or nothing, with the products locked in a fixed order (no deadlock between
     * two checkouts). Store products are not touched (their store keeps the stock). Must run inside the caller's
     * transaction.
     *
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     * @return list<array{product_id: string, variant_id: string|null, wanted: int, available: int}> what is short (empty: taken)
     */
    public function take(array $lines): array
    {
        $byProduct = $this->lockLines($lines);
        $short = [];
        foreach (self::grouped($lines) as $key => $qty) {
            [$productId, $variantId] = self::split($key);
            $product = $byProduct[$productId] ?? null;
            if ($product === null) {
                continue;
            }
            $current = self::stockIn($product, $variantId);
            if ($current !== null && $current < $qty) {
                $short[] = ['product_id' => $productId, 'variant_id' => $variantId, 'wanted' => $qty, 'available' => max(0, $current)];
            }
        }
        if ($short !== []) {
            return $short;
        }
        $this->move($byProduct, $lines, -1);

        return [];
    }

    /**
     * Locks the built-in products of these lines until the caller's transaction ends, so the stock read next is the stock
     * taken (the order form, #112). Always in id order.
     *
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     */
    public function lock(array $lines): void
    {
        $this->lockLines($lines);
    }

    /**
     * Takes what is there of each line, never below zero (#112: an agent may sell what ran out, knowingly). A store's
     * product or one without tracked stock gives nothing to take. Must run inside the caller's transaction.
     *
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     * @return list<int> how many were taken, line by line (what a cancelled order gives back)
     */
    public function takeWhatIsThere(array $lines): array
    {
        $byProduct = $this->lockLines($lines);
        $left = [];
        $taken = [];
        $take = [];
        foreach ($lines as $i => $l) {
            $product = $byProduct[$l['product_id']] ?? null;
            $key = $l['product_id'].'|'.($l['variant_id'] ?? '');
            $left[$key] ??= $product === null ? null : self::stockIn($product, $l['variant_id']);
            $taken[$i] = $left[$key] === null ? 0 : min($l['quantity'], max(0, $left[$key]));
            if ($taken[$i] > 0) {
                $left[$key] -= $taken[$i];
                $take[] = [...$l, 'quantity' => $taken[$i]];
            }
        }
        $this->move($byProduct, $take, -1);

        return array_values($taken);
    }

    /**
     * Puts these quantities back (an order from a chat checkout was cancelled). Tracked stock only; untracked stays
     * untracked. Must run inside the caller's transaction.
     *
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     */
    public function giveBack(array $lines): void
    {
        $this->move($this->lockLines($lines), $lines, 1);
    }

    /**
     * @param  array<string, Product>  $byProduct
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     */
    private function move(array $byProduct, array $lines, int $sign): void
    {
        $touched = [];
        foreach (self::grouped($lines) as $key => $qty) {
            [$productId, $variantId] = self::split($key);
            $product = $byProduct[$productId] ?? null;
            if ($product === null) {
                continue;
            }
            if ($variantId !== null) {
                $variants = $product->variants;
                foreach ($variants as $i => $v) {
                    if ((string) ($v['external_id'] ?? '') === $variantId && isset($v['stock']) && is_numeric($v['stock'])) {
                        $variants[$i]['stock'] = max(0, (int) $v['stock'] + $sign * $qty);
                    }
                }
                $product->variants = array_values($variants);
                $product->stock = self::sumStock($product->variants);
            } elseif ($product->stock !== null) {
                $product->stock = max(0, $product->stock + $sign * $qty);
            }
            $touched[$productId] = $product;
        }
        foreach ($touched as $product) {
            $product->source_updated_at = now();
            $product->save();
        }
    }

    /**
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     * @return array<string, Product> the built-in products of these lines, locked
     */
    private function lockLines(array $lines): array
    {
        $ids = array_values(array_unique(array_map(fn (array $l): string => $l['product_id'], $lines)));
        sort($ids);
        if ($ids === []) {
            return [];
        }

        return Product::query()->whereIn('id', $ids)->where('source', 'builtin')->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    /**
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $lines
     * @return array<string, int> quantity by "product|variant"
     */
    private static function grouped(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $k = $l['product_id'].'|'.($l['variant_id'] ?? '');
            $out[$k] = ($out[$k] ?? 0) + $l['quantity'];
        }

        return $out;
    }

    /** @return array{0: string, 1: string|null} */
    private static function split(string $key): array
    {
        [$p, $v] = explode('|', $key, 2);

        return [$p, $v === '' ? null : $v];
    }

    private static function stockIn(Product $product, ?string $variantId): ?int
    {
        if ($variantId === null) {
            return $product->stock;
        }
        foreach ($product->variants as $v) {
            if ((string) ($v['external_id'] ?? '') === $variantId) {
                return isset($v['stock']) && is_numeric($v['stock']) ? (int) $v['stock'] : null;
            }
        }

        return 0;
    }

    /** @param list<array<string, mixed>> $variants */
    private static function sumStock(array $variants): ?int
    {
        $tracked = array_filter($variants, fn (array $v): bool => isset($v['stock']) && is_numeric($v['stock']));

        return $tracked === [] ? null : array_sum(array_map(fn (array $v): int => (int) $v['stock'], $tracked));
    }

    private function lockBuiltIn(string $id): Product
    {
        /** @var Product|null $product */
        $product = Product::query()->whereKey($id)->where('status', '<>', 'deleted')->lockForUpdate()->first();
        if ($product === null) {
            throw Problem::notFound();
        }
        if (! $product->isBuiltIn()) {
            throw Problem::conflict('product-synced', 'This product comes from a connected store: change it there, Trik follows.');
        }

        return $product;
    }

    /** @param array<string, mixed> $data */
    private function apply(Product $product, array $data): void
    {
        foreach (['title', 'description', 'status', 'price', 'currency', 'weight_grams', 'image_url', 'url'] as $field) {
            if (array_key_exists($field, $data)) {
                $product->{$field} = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
            }
        }
        if (array_key_exists('sku', $data)) {
            $sku = is_string($data['sku']) && trim($data['sku']) !== '' ? trim($data['sku']) : null;
            if ($sku !== null && Product::query()->where('source', 'builtin')->where('status', '<>', 'deleted')->whereRaw('lower(sku) = ?', [mb_strtolower($sku)])->whereKeyNot($product->id)->exists()) {
                throw Problem::invalid(['sku' => ['Another product already has this SKU.']]);
            }
            $product->sku = $sku;
        }
        if (array_key_exists('media_id', $data)) {
            $mediaId = is_string($data['media_id']) ? $data['media_id'] : null;
            if ($mediaId !== null) {
                $file = $this->media->find($mediaId);
                if ($file === null || $file->kind !== MediaKind::Image || in_array($file->status, [MediaStatus::Infected, MediaStatus::Failed, MediaStatus::Deleted], true)) {
                    throw Problem::invalid(['media_id' => ['No such image in your files.']]);
                }
            }
            $product->media_id = $mediaId;
        }
        if (array_key_exists('variants', $data)) {
            $product->variants = $this->variants((array) $data['variants'], $product->variants);
            $product->stock = self::sumStock($product->variants);
        } elseif (array_key_exists('stock', $data)) {
            if ($product->variants !== []) {
                throw Problem::invalid(['stock' => ['This product has variants: set the stock of each variant.']]);
            }
            $product->stock = $data['stock'] === null ? null : (int) $data['stock'];
        }
    }

    /**
     * @param  array<mixed>  $given
     * @param  list<array<string, mixed>>  $old
     * @return list<array{external_id: string, title: string, sku: string|null, price: int|null, stock: int|null}>
     */
    private function variants(array $given, array $old): array
    {
        $oldIds = array_map(fn (array $v): string => (string) ($v['external_id'] ?? ''), $old);
        $out = [];
        $skus = [];
        foreach ($given as $i => $v) {
            if (! is_array($v)) {
                continue;
            }
            $id = is_string($v['id'] ?? null) && $v['id'] !== '' ? $v['id'] : null;
            if ($id !== null && ! in_array($id, $oldIds, true)) {
                throw Problem::invalid(["variants.{$i}.id" => ['No such variant: leave the id out to add one.']]);
            }
            $sku = is_string($v['sku'] ?? null) && trim($v['sku']) !== '' ? trim($v['sku']) : null;
            if ($sku !== null) {
                $k = mb_strtolower($sku);
                if (isset($skus[$k])) {
                    throw Problem::invalid(["variants.{$i}.sku" => ['Two variants have the same SKU.']]);
                }
                $skus[$k] = true;
            }
            $out[] = [
                'external_id' => $id ?? (string) Str::uuid7(),
                'title' => trim((string) $v['title']),
                'sku' => $sku,
                'price' => isset($v['price']) ? (int) $v['price'] : null,
                'stock' => isset($v['stock']) ? (int) $v['stock'] : null,
            ];
        }

        return $out;
    }
}
