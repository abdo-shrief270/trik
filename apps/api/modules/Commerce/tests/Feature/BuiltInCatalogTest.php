<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Catalog\BuiltInCatalog;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The built-in catalogue (#119) and collections (#213), next to the products synced from stores. */
beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all']);
    $this->owner = ownerWithWorkspace('Catalogue Store');
    $this->ws = $this->owner['workspace'];
});

function catalogPost(array $headers, string $path, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'k-'.Str::random(10)])->postJson($path, $body);
}

/** A product synced from a store, as the connectors write it. */
function syncedProduct(string $ws, string $title = 'Store hoodie', ?int $stock = 5): string
{
    return inWs($ws, function () use ($ws, $title, $stock): string {
        $store = (string) Str::uuid7();
        DB::table('commerce_stores')->insert(['id' => $store, 'workspace_id' => $ws, 'platform' => 'shopify', 'shop_domain' => 'cat-'.substr($store, -8).'.myshopify.com', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::uuid7();
        DB::table('commerce_products')->insert(['id' => $id, 'workspace_id' => $ws, 'store_id' => $store, 'external_id' => '9001', 'title' => $title, 'sku' => 'HOOD-1',
            'price' => 60000, 'currency' => 'EGP', 'stock' => $stock, 'variants' => json_encode([['external_id' => '4411', 'title' => 'M', 'sku' => 'HOOD-1', 'price' => 60000, 'stock' => $stock]]), 'source_updated_at' => now()]);

        return $id;
    });
}

it('adds, changes and removes built-in products with variants, SKUs, prices, stock, weight and images', function (): void {
    $created = catalogPost($this->owner['headers'], '/v1/catalog/products', [
        'title' => 'قميص كتان', 'description' => 'قطن مصري', 'sku' => 'SHIRT-1', 'price' => 45000, 'weight_grams' => 300,
        'image_url' => 'https://cdn.example.com/shirt.jpg',
        'variants' => [['title' => 'M', 'sku' => 'SHIRT-1-M', 'stock' => 3], ['title' => 'L', 'sku' => 'SHIRT-1-L', 'price' => 47000, 'stock' => 0]],
    ])->assertCreated()
        ->assertJsonPath('data.source', 'builtin')->assertJsonPath('data.store_id', null)->assertJsonPath('data.editable', true)
        ->assertJsonPath('data.stock', 3)->assertJsonPath('data.in_stock', true)->assertJsonPath('data.currency', 'EGP')
        ->assertJsonPath('data.variants.1.price', 47000)->json('data');

    // a SKU names one built-in product
    catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Other', 'sku' => 'shirt-1', 'price' => 1])->assertStatus(422);
    // forged fields are refused, not ignored
    catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'x', 'price' => 1, 'source' => 'store', 'workspace_id' => (string) Str::uuid7()])
        ->assertStatus(422)->assertJsonPath('errors.source.0', 'This field is not accepted.');
    catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'x', 'price' => 1, 'image_url' => 'http://insecure.example.com/x.jpg'])->assertStatus(422);

    $id = $created['id'];
    $m = $created['variants'][0]['id'];
    inboxAs($this->owner['headers'])->patchJson("/v1/catalog/products/{$id}", ['price' => 42000, 'variants' => [['id' => $m, 'title' => 'M', 'sku' => 'SHIRT-1-M', 'stock' => 3]]])
        ->assertOk()->assertJsonPath('data.price', 42000)->assertJsonCount(1, 'data.variants')->assertJsonPath('data.variants.0.id', $m);
    inboxAs($this->owner['headers'])->patchJson("/v1/catalog/products/{$id}", ['variants' => [['id' => 'not-mine', 'title' => 'X']]])->assertStatus(422);

    // stock: adjust a variant, never below zero; the product's stock is the variants' sum
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$id}/stock", ['variant_id' => $m, 'adjust' => 4])->assertOk()->assertJsonPath('data.stock', 7);
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$id}/stock", ['variant_id' => $m, 'adjust' => -8])->assertStatus(422);
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$id}/stock", ['set' => 1])->assertStatus(422); // has variants
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$id}/stock", ['variant_id' => $m, 'set' => 0, 'adjust' => 1])->assertStatus(422);

    $plain = catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Mug', 'price' => 9900])->assertCreated()->assertJsonPath('data.stock', null)->json('data.id');
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$plain}/stock", ['set' => 2])->assertOk()->assertJsonPath('data.stock', 2);
    catalogPost($this->owner['headers'], "/v1/catalog/products/{$plain}/stock", ['set' => null])->assertOk()->assertJsonPath('data.stock', null);

    // listing: built-in and synced together, filtered by source and search
    $synced = syncedProduct($this->ws);
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/products')->assertOk()->assertJsonCount(3, 'data');
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/products?source=store')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.editable', false);
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/products?q=SHIRT')->assertOk()->assertJsonCount(1, 'data');

    // a synced product is read-only here: its store is the source of truth
    inboxAs($this->owner['headers'])->patchJson("/v1/catalog/products/{$synced}", ['price' => 1])->assertStatus(409)->assertJsonPath('code', 'product-synced');
    inboxAs($this->owner['headers'])->deleteJson("/v1/catalog/products/{$synced}")->assertStatus(409);

    // removing frees the SKU and hides the product; orders and carts keep their reference
    inboxAs($this->owner['headers'])->deleteJson("/v1/catalog/products/{$id}")->assertNoContent();
    inboxAs($this->owner['headers'])->getJson("/v1/catalog/products/{$id}")->assertNotFound();
    catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'New shirt', 'sku' => 'SHIRT-1', 'price' => 1])->assertCreated();
    expect(inWs($this->ws, fn () => DB::table('commerce_products')->where('id', $id)->value('status')))->toBe('deleted');
});

it('takes stock all or nothing and gives it back, never below zero', function (): void {
    $id = catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Mug', 'price' => 9900, 'stock' => 2])->assertCreated()->json('data.id');
    $untracked = catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Sticker', 'price' => 500])->assertCreated()->json('data.id');

    inWs($this->ws, function () use ($id, $untracked): void {
        $catalog = app(BuiltInCatalog::class);
        $short = $catalog->take([['product_id' => $id, 'variant_id' => null, 'quantity' => 3], ['product_id' => $untracked, 'variant_id' => null, 'quantity' => 50]]);
        expect($short)->toBe([['product_id' => $id, 'variant_id' => null, 'wanted' => 3, 'available' => 2]])
            ->and(app(ProductCatalog::class)->find([$id])[0]['stock'])->toBe(2); // nothing taken
        expect($catalog->take([['product_id' => $id, 'variant_id' => null, 'quantity' => 1], ['product_id' => $id, 'variant_id' => null, 'quantity' => 1]]))->toBe([]);
        expect(app(ProductCatalog::class)->find([$id])[0]['stock'])->toBe(0);
        $catalog->giveBack([['product_id' => $id, 'variant_id' => null, 'quantity' => 2], ['product_id' => $untracked, 'variant_id' => null, 'quantity' => 1]]);
        expect(app(ProductCatalog::class)->find([$id])[0]['stock'])->toBe(2)
            ->and(app(ProductCatalog::class)->find([$untracked])[0]['stock'])->toBeNull();
    });
});

it('keeps collections of built-in and synced products in order', function (): void {
    $a = catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Mug', 'price' => 9900])->json('data.id');
    $b = syncedProduct($this->ws);
    $c = catalogPost($this->owner['headers'], '/v1/catalog/collections', ['name' => 'Gifts', 'product_ids' => [$b, $a]])->assertCreated()
        ->assertJsonPath('data.product_ids', [$b, $a])->json('data.id');
    catalogPost($this->owner['headers'], '/v1/catalog/collections', ['name' => 'gifts', 'product_ids' => []])->assertStatus(422);
    catalogPost($this->owner['headers'], '/v1/catalog/collections', ['name' => 'Bad', 'product_ids' => [(string) Str::uuid7()]])->assertStatus(422);
    inboxAs($this->owner['headers'])->patchJson("/v1/catalog/collections/{$c}", ['product_ids' => [$a]])->assertOk()->assertJsonPath('data.product_ids', [$a]);
    expect(inWs($this->ws, fn () => array_column(app(ProductCatalog::class)->collection($c) ?? [], 'id')))->toBe([$a]);
    inboxAs($this->owner['headers'])->getJson("/v1/catalog/products?collection_id={$c}")->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->owner['headers'])->deleteJson("/v1/catalog/collections/{$c}")->assertNoContent();
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/collections')->assertOk()->assertJsonCount(0, 'data');
});

it('keeps the catalogue inside its workspace and behind its permissions and flag', function (): void {
    $id = catalogPost($this->owner['headers'], '/v1/catalog/products', ['title' => 'Mug', 'price' => 9900])->json('data.id');
    $c = catalogPost($this->owner['headers'], '/v1/catalog/collections', ['name' => 'Gifts', 'product_ids' => [$id]])->json('data.id');

    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->getJson("/v1/catalog/products/{$id}")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/catalog/products/{$id}", ['price' => 1])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/catalog/products/{$id}")->assertNotFound();
    catalogPost($other['headers'], "/v1/catalog/products/{$id}/stock", ['set' => 1])->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/catalog/collections/{$c}", ['name' => 'x'])->assertNotFound();
    catalogPost($other['headers'], '/v1/catalog/collections', ['name' => 'Steal', 'product_ids' => [$id]])->assertStatus(422);
    inboxAs($other['headers'])->getJson('/v1/catalog/products')->assertOk()->assertJsonCount(0, 'data');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/catalog/products')->assertOk()->assertJsonCount(1, 'data');
    catalogPost($agent['headers'], '/v1/catalog/products', ['title' => 'x', 'price' => 1])->assertForbidden();
    inboxAs($agent['headers'])->patchJson("/v1/catalog/products/{$id}", ['price' => 1])->assertForbidden();

    config(['trik.features.chat_commerce' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/products')->assertNotFound();
});
