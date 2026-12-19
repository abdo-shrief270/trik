<?php

declare(strict_types=1);

use App\Support\Commerce\InStockProducts;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\Selling\Application\ShopperReplies;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

/* Review follow-ups of selling in chat (#587): product pictures from the seller's files, stock given back for what a
   cancelled order still holds, one "add" per tap whatever the retries, and products read through Commerce. */
beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all', 'trik.features.interactive_messages' => 'all', 'campaigns.quiet_hours' => 'off']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $s = inboxWithConversation('Follow-ups Store');
    $this->ws = $s['workspace'];
    $this->headers = $s['headers'];
    $this->conversation = $s['conversation'];
    $this->number = $s['number'];
});

function sfuPost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'sf-'.Str::random(12)])->postJson($path, $body);
}

function sfuProduct(array $headers, array $body): string
{
    return (string) sfuPost($headers, '/v1/catalog/products', $body)->assertCreated()->json('data.id');
}

it('shows a product\'s own picture from the seller\'s files on its card, uploaded by the send job', function (): void {
    Storage::fake('media');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $file = inWs($this->ws, fn () => app(MediaLibrary::class)->storeInbound($png, MediaKind::Image, 'lamp.png'))->id;
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $file)->update(['status' => 'clean']));
    $lamp = sfuProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'media_id' => $file, 'image_url' => 'https://cdn.example.com/other.jpg']);

    $n = count($this->fake->sent);
    sfuPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/messages", ['type' => 'product', 'product' => ['product_id' => $lamp]])->assertAccepted();
    $card = $this->fake->sent[$n]['message'];
    // the stored picture wins over the link; the provider got it uploaded and the card carries its media id
    expect($card)->toBeInstanceOf(ButtonsMessage::class)
        ->and($card->headerImage)->toBeNull()
        ->and($card->headerImageFileId)->toBeNull()
        ->and($card->headerImageId)->toStartWith('fake-media-')
        ->and(array_key_first($card->buttons))->toBe(ShopperReply::add($lamp));

    // a picture that can no longer be sent leaves the card without it, never unsent
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $file)->update(['status' => 'infected']));
    $n = count($this->fake->sent);
    sfuPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/messages", ['type' => 'product', 'product' => ['product_id' => $lamp]])->assertAccepted();
    expect($this->fake->sent[$n]['message'])->toBeInstanceOf(ButtonsMessage::class)
        ->headerImageId->toBeNull()->headerImageFileId->toBeNull();
});

it('gives back only what a cancelled order still holds when an agent changed its lines after the checkout', function (): void {
    $shirt = sfuProduct($this->headers, ['title' => 'Shirt', 'sku' => 'SHIRT-9', 'price' => 30000, 'stock' => 5]);
    $mug = sfuProduct($this->headers, ['title' => 'Mug', 'sku' => 'MUG-9', 'price' => 10000, 'stock' => 4]);
    sfuPost($this->headers, '/v1/selling/shipping-rates', ['base_fee' => 5000])->assertCreated();
    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    sfuPost($this->headers, "{$base}/items", ['product_id' => $shirt, 'quantity' => 3])->assertOk();
    sfuPost($this->headers, "{$base}/items", ['product_id' => $mug, 'quantity' => 2])->assertOk();
    inboxAs($this->headers)->patchJson($base, ['address' => ['raw' => '12 شارع التحرير، الدقي، الجيزة', 'governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12']])->assertOk();
    $order = sfuPost($this->headers, "{$base}/checkout")->assertCreated()->json('data.order.id');
    $stock = fn (string $id): ?int => inWs($this->ws, fn () => app(ProductCatalog::class)->find([$id])[0]['stock']);
    expect([$stock($shirt), $stock($mug)])->toBe([2, 2]);

    // the customer asked for one shirt only and no mug (an edit keeps the SKU, not the checkout's reference)
    inWs($this->ws, fn () => app(ManageOrder::class)->editItems($order, [new OrderItemInput('Shirt', 1, 30000, 'SHIRT-9')], null, null, null));
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Cancelled, null, 'agent', 'changed mind', CancelReason::CustomerCancelled));

    // one shirt comes back (not three), no mug (the order no longer held them); the rest were never the order's
    expect([$stock($shirt), $stock($mug)])->toBe([3, 2])
        ->and(inWs($this->ws, fn () => Cart::query()->where('order_id', $order)->value('stock_returned_at')))->not->toBeNull();
});

it('adds an item once per tap when the answer fails and the job is retried', function (): void {
    $mug = sfuProduct($this->headers, ['title' => 'Mug', 'price' => 10000, 'stock' => 5]);
    $reply = ShopperReply::parse(ShopperReply::add($mug));
    $messageId = (string) Str::uuid7();

    // the first run adds the item (its answer may then fail); the retry of the same tap only answers
    expect(inWs($this->ws, fn () => app(ShopperReplies::class)->handle($reply, '201012345678', $messageId)))->toBe('added')
        ->and(inWs($this->ws, fn () => app(ShopperReplies::class)->handle($reply, '201012345678', $messageId)))->toBe('added-before');
    $cart = inWs($this->ws, fn () => Cart::query()->where('conversation_id', $this->conversation)->where('status', 'open')->sole());
    expect(array_column($cart->items, 'quantity'))->toBe([1]);

    // another tap is another message: one more
    inWs($this->ws, fn () => app(ShopperReplies::class)->handle($reply, '201012345678', (string) Str::uuid7()));
    expect(array_column(inWs($this->ws, fn () => $cart->refresh())->items, 'quantity'))->toBe([2]);

    // through the webhook: the same delivery twice (a redelivery the drain drops) and two taps
    tapButton($this->number, ShopperReply::add($mug), id: 'wamid.SF1');
    tapButton($this->number, ShopperReply::add($mug), id: 'wamid.SF1');
    expect(array_column(inWs($this->ws, fn () => $cart->refresh())->items, 'quantity'))->toBe([3]);
});

it('reads products through Commerce: no query of its tables from Selling', function (): void {
    $found = [];
    $dir = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));
    foreach ($dir as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && preg_match_all('/\bcommerce_[a-z_]+\b/', (string) file_get_contents($file->getPathname()), $m) > 0) {
            $found[] = basename($file->getPathname()).': '.implode(', ', array_unique($m[0]));
        }
    }
    expect($found)->toBe([]);

    // the reader answers for the active workspace only
    $on = sfuProduct($this->headers, ['title' => 'On', 'price' => 100, 'stock' => 2]);
    $off = sfuProduct($this->headers, ['title' => 'Off', 'price' => 100, 'stock' => 0]);
    $untracked = sfuProduct($this->headers, ['title' => 'Untracked', 'price' => 100]);
    $elsewhere = ownerWithWorkspace('Elsewhere');
    $theirs = sfuProduct($elsewhere['headers'], ['title' => 'Theirs', 'price' => 100, 'stock' => 2]);
    $in = inWs($this->ws, fn () => app(InStockProducts::class)->inStock([$on, $off, $untracked, $theirs]));
    expect($in)->toEqualCanonicalizing([$on, $untracked]);
});
