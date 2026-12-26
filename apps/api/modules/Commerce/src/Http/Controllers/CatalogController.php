<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Commerce\Application\Catalog\BuiltInCatalog;
use Modules\Commerce\Application\Catalog\CatalogPresenter;
use Modules\Commerce\Application\Catalog\Collections;
use Modules\Commerce\Application\Catalog\ProductPictures;
use Modules\Commerce\Infrastructure\Models\Collection;
use Modules\Commerce\Infrastructure\Models\Product;
use Modules\Workspaces\Application\WorkspaceLocale;

/** The catalogue (#119, #213): built-in products to manage, synced ones to read, and collections. */
final class CatalogController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'source' => ['sometimes', 'in:builtin,store'],
            'status' => ['sometimes', 'in:active,draft,archived'],
            'in_stock' => QueryFlag::rules(),
            'collection_id' => ['sometimes', 'uuid'],
        ]);
        $q = Product::query()->where('status', '<>', 'deleted')->orderByDesc('created_at')->orderByDesc('id');
        if ($request->filled('q')) {
            $like = '%'.addcslashes(trim($request->string('q')->toString()), '%_\\').'%';
            $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('sku', 'ilike', $like));
        }
        if ($request->filled('source')) {
            $q->where('source', $request->string('source')->toString());
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }
        if ($request->has('in_stock')) {
            $request->boolean('in_stock')
                ? $q->where(fn ($w) => $w->whereNull('stock')->orWhere('stock', '>', 0))
                : $q->where('stock', '<=', 0);
        }
        if ($request->filled('collection_id')) {
            $q->whereIn('id', fn ($s) => $s->from('commerce_collection_products')->where('collection_id', $request->string('collection_id')->toString())->select('product_id'));
        }
        $page = $q->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        $currency = self::currency();

        return CursorPage::response($page, fn (Product $p): array => CatalogPresenter::product($p, $currency));
    }

    public function show(string $product): JsonResponse
    {
        return response()->json(['data' => CatalogPresenter::product(self::product($product), self::currency())]);
    }

    public function store(Request $request, BuiltInCatalog $catalog): JsonResponse
    {
        $data = self::strict($request, BuiltInCatalog::rules(true));
        $actor = $request->user()?->getAuthIdentifier();

        return response()->json(['data' => CatalogPresenter::product($catalog->create($data, is_string($actor) ? $actor : null)->refresh(), self::currency())], 201);
    }

    public function update(Request $request, string $product, BuiltInCatalog $catalog): JsonResponse
    {
        $data = self::strict($request, BuiltInCatalog::rules(false));

        return response()->json(['data' => CatalogPresenter::product($catalog->update($product, $data)->refresh(), self::currency())]);
    }

    public function destroy(string $product, BuiltInCatalog $catalog): Response
    {
        $catalog->delete($product);

        return response()->noContent();
    }

    /** Sets (`set`, null stops tracking) or adjusts (`adjust`, + or −) the stock of a product or one of its variants. */
    public function stock(Request $request, string $product, BuiltInCatalog $catalog): JsonResponse
    {
        $data = self::strict($request, [
            'variant_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'set' => ['sometimes', 'prohibits:adjust', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'adjust' => ['sometimes', 'integer', 'min:-1000000', 'max:1000000'],
        ]);
        if (! array_key_exists('set', $data) && ! array_key_exists('adjust', $data)) {
            throw Problem::invalid(['set' => ['Send `set` (null stops tracking) or `adjust`.']]);
        }
        $variant = is_string($data['variant_id'] ?? null) ? $data['variant_id'] : null;
        $updated = $catalog->changeStock($product, $variant, isset($data['set']) ? (int) $data['set'] : null, isset($data['adjust']) ? (int) $data['adjust'] : null, array_key_exists('set', $data));

        return response()->json(['data' => CatalogPresenter::product($updated->refresh(), self::currency())]);
    }

    /** The pictures of these products as small data URIs; `pending` ones are being fetched (ask again in a moment). */
    public function pictures(Request $request, ProductPictures $pictures): JsonResponse
    {
        $id = '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}';
        $data = $request->validate(['ids' => ['required', 'string', 'max:800', "regex:/^{$id}(?:,{$id}){0,".(ProductPictures::MAX_IDS - 1).'}$/D']]);

        return response()->json(['data' => $pictures->of(explode(',', strtolower((string) $data['ids'])))])->header('Cache-Control', 'no-store');
    }

    public function collections(Request $request): JsonResponse
    {
        $page = Collection::query()->orderBy('name')->orderBy('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (Collection $c): array => CatalogPresenter::collection($c));
    }

    public function storeCollection(Request $request, Collections $collections): JsonResponse
    {
        $data = self::strict($request, Collections::rules(true));
        $actor = $request->user()?->getAuthIdentifier();

        return response()->json(['data' => CatalogPresenter::collection($collections->create($data, is_string($actor) ? $actor : null)->refresh())], 201);
    }

    public function updateCollection(Request $request, string $collection, Collections $collections): JsonResponse
    {
        $data = self::strict($request, Collections::rules(false));

        return response()->json(['data' => CatalogPresenter::collection($collections->update($collection, $data)->refresh())]);
    }

    public function destroyCollection(string $collection, Collections $collections): Response
    {
        $collections->delete($collection);

        return response()->noContent();
    }

    private static function product(string $id): Product
    {
        /** @var Product|null $p */
        $p = Product::query()->whereKey($id)->where('status', '<>', 'deleted')->first();

        return $p ?? throw Problem::notFound();
    }

    /**
     * Validates and refuses fields the endpoint doesn't take (a forged `workspace_id`, `source`, `store_id`…).
     *
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private static function strict(Request $request, array $rules): array
    {
        $top = array_values(array_unique(array_map(fn (string $k): string => explode('.', $k)[0], array_keys($rules))));
        $unknown = array_values(array_diff(array_keys($request->all()), $top));
        if ($unknown !== []) {
            throw Problem::invalid(array_fill_keys($unknown, ['This field is not accepted.']));
        }

        return $request->validate($rules);
    }

    private static function currency(): string
    {
        return app(WorkspaceLocale::class)->get(app(TenantContext::class)->require())['currency'];
    }
}
