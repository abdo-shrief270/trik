<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Media\Application\Jobs\ScanMedia;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Infrastructure\Scanners\FakeScanner;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\FetchInboundMedia;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\MediaFile as ProviderFile;
use Modules\WhatsApp\Domain\Messages\CtaUrlMessage;
use Modules\WhatsApp\Domain\Messages\ReactionMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;

const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function (): void {
    Storage::fake('media');
    app()->instance(Realtime::class, $this->realtime = new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $this->inbox = inboxWithConversation('Media Inbox');
    $this->ws = $this->inbox['workspace'];
    $this->number = $this->inbox['number'];
    $this->headers = $this->inbox['headers'];
    $this->conversation = $this->inbox['conversation'];
});

/** A customer's message of any type, through the webhook. */
function customerSends(WhatsAppNumber $number, array $message, string $id = ''): string
{
    $id = $id !== '' ? $id : 'wamid.'.Str::random(10);
    deliver($number, CloudApi::wrap($number->external_id, [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201012345678']],
        'messages' => [['from' => '201012345678', 'id' => $id, 'timestamp' => (string) time(), ...$message]],
    ]));

    return $id;
}

function inboxMessages(array $headers, string $conversation): array
{
    return inboxAs($headers)->getJson("/v1/inbox/conversations/{$conversation}/messages")->assertOk()->json('data');
}

function inboxReply(array $headers, string $conversation, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'r-'.Str::random(8)])->postJson("/v1/inbox/conversations/{$conversation}/messages", $body);
}

it('downloads an inbound image on the queue, scans it and attaches it to the message', function (): void {
    $this->fake->media['img-1'] = new ProviderFile('image/png', base64_decode(PNG_1PX));
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'img-1', 'mime_type' => 'image/png', 'caption' => 'ده المنتج']]);

    $latest = inboxMessages($this->headers, $this->conversation)[0];
    expect($this->fake->downloads)->toBe(['img-1'])
        ->and($latest['type'])->toBe('image')
        ->and($latest['attachment'])->toMatchArray(['kind' => 'image', 'status' => 'clean', 'mime_type' => 'image/png', 'source' => 'inbound'])
        ->and($latest['content'])->not->toHaveKey('raw');
    inboxAs($this->headers)->getJson("/v1/media/{$latest['attachment']['id']}/url")->assertOk();
    expect(collect($this->realtime->sent)->pluck('data.type'))->toContain('message.attachment');

    // a second delivery of the same message (a webhook retry) downloads nothing more
    deliver($this->number, CloudApi::wrap($this->number->external_id, ['messages' => [['from' => '201012345678', 'id' => $latest['provider_message_id'], 'timestamp' => (string) time(), 'type' => 'image', 'image' => ['id' => 'img-1']]]]));
    expect($this->fake->downloads)->toBe(['img-1']);
});

it('stores a download streamed to disk and deletes its temporary copy', function (): void {
    $tmp = (string) tempnam(sys_get_temp_dir(), 'trik-test-');
    file_put_contents($tmp, base64_decode(PNG_1PX));
    $this->fake->media['img-disk'] = new ProviderFile('image/png', path: $tmp);
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'img-disk', 'mime_type' => 'image/png']]);

    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment'])->toMatchArray(['status' => 'clean', 'mime_type' => 'image/png', 'size' => strlen((string) base64_decode(PNG_1PX))])
        ->and(is_file($tmp))->toBeFalse();
});

it('keeps one file when two runs of the same download overlap', function (): void {
    $this->fake->media['img-twice'] = new ProviderFile('image/png', base64_decode(PNG_1PX));
    $first = null;
    // another worker stores and attaches the file while this one is still downloading
    $this->fake->whileDownloading = function () use (&$first): void {
        $this->fake->whileDownloading = null;
        $message = Message::query()->where('body->media_id', 'img-twice')->firstOrFail();
        $first = app(MediaLibrary::class)->storeInbound(base64_decode(PNG_1PX), MediaKind::Image, null);
        DB::update("update whatsapp_messages set body = body || jsonb_build_object('attachment_id', ?::text, 'attachment_status', 'stored') where id = ?", [$first->id, $message->id]);
    };
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'img-twice', 'mime_type' => 'image/png']]);

    $latest = inboxMessages($this->headers, $this->conversation)[0];
    expect($latest['attachment']['id'])->toBe($first?->id);
    $rows = inWs($this->ws, fn () => DB::table('media_files')->orderBy('created_at')->get(['id', 'status'])->all());
    expect(collect($rows)->where('status', '!=', 'deleted')->pluck('id')->all())->toBe([$first?->id])
        ->and(inWs($this->ws, fn () => DB::table('media_usage')->value('files')))->toBe(1);
});

it('never downloads inside the webhook batch, one job per ten files', function (): void {
    Queue::fake([FetchInboundMedia::class]);
    deliver($this->number, CloudApi::wrap($this->number->external_id, [
        'messages' => array_map(fn (int $i): array => ['from' => '201012345678', 'id' => "wamid.M{$i}", 'timestamp' => (string) time(), 'type' => 'document', 'document' => ['id' => "doc-{$i}", 'filename' => "f{$i}.pdf"]], range(1, 12)),
    ]));

    expect($this->fake->downloads)->toBe([]);
    Queue::assertPushed(FetchInboundMedia::class, 2);
    Queue::assertPushed(FetchInboundMedia::class, fn (FetchInboundMedia $job): bool => count($job->items) === 10 && $job->items[0]['filename'] === 'f1.pdf');
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment'])->toMatchArray(['status' => 'downloading', 'kind' => 'document', 'filename' => 'f12.pdf']);
});

it('marks an expired media id, a file over the limit and an infected file', function (): void {
    $this->fake->mediaFailure = new ProviderRequestFailed('Media not found', false, 404, '131052');
    customerSends($this->number, ['type' => 'video', 'video' => ['id' => 'gone-1']]);
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment']['status'])->toBe('expired');

    $this->fake->mediaFailure = null;
    config(['media.max_kb.sticker' => 1]);
    $this->fake->media['big-1'] = new ProviderFile('image/webp', str_repeat('a', 4096));
    customerSends($this->number, ['type' => 'sticker', 'sticker' => ['id' => 'big-1']]);
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment']['status'])->toBe('too_large');

    $this->fake->media['eicar'] = new ProviderFile('text/plain', FakeScanner::EICAR);
    customerSends($this->number, ['type' => 'document', 'document' => ['id' => 'eicar', 'filename' => 'invoice.pdf']]);
    $infected = inboxMessages($this->headers, $this->conversation)[0]['attachment'];
    expect($infected['status'])->toBe('infected');
    inboxAs($this->headers)->getJson("/v1/media/{$infected['id']}/url")->assertStatus(409)->assertJsonPath('code', 'media-quarantined');
});

it('retries a provider outage and stores the file once it is back', function (): void {
    Queue::fake([FetchInboundMedia::class]);
    customerSends($this->number, ['type' => 'audio', 'audio' => ['id' => 'aud-1', 'voice' => true]]);
    /** @var FetchInboundMedia $job */
    $job = Queue::pushed(FetchInboundMedia::class)->first();

    $this->fake->mediaFailure = new ProviderRequestFailed('busy', true, 503, '2');
    expect(fn () => inWs($this->ws, fn () => app()->call([$job, 'handle'])))->toThrow(ProviderRequestFailed::class);
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment']['status'])->toBe('downloading');

    $this->fake->mediaFailure = null;
    $this->fake->media['aud-1'] = new ProviderFile('audio/ogg', "OggS\x00\x02".str_repeat("\0", 20)."\x01\x13OpusHead".str_repeat("\0", 30));
    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment'])->toMatchArray(['status' => 'clean', 'kind' => 'audio', 'voice' => true]);

    // after the last try, what is left is marked failed (never stuck on "downloading")
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'img-9']]);
    $last = Queue::pushed(FetchInboundMedia::class)->last();
    inWs($this->ws, fn () => $last->failed(new RuntimeException('gave up')));
    expect(inboxMessages($this->headers, $this->conversation)[0]['attachment']['status'])->toBe('failed');
});

it('records a System Lab number\'s files clean without running the scanner (ADR 0014)', function (): void {
    Queue::fake([FetchInboundMedia::class, ScanMedia::class]);
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'lab-media-1']]);
    $job = Queue::pushed(FetchInboundMedia::class)->first();
    inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('id', $this->number->id)->update(['provider' => 'lab', 'is_test' => true])); // a test number (#268) may use the Lab provider

    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    $file = inboxMessages($this->headers, $this->conversation)[0]['attachment'];
    expect($file['status'])->toBe('clean')
        ->and(inWs($this->ws, fn () => DB::table('media_files')->where('id', $file['id'])->value('scanner')))->toBe('lab');
    Queue::assertNotPushed(ScanMedia::class);
});

it('leaves files alone where the media flag is off', function (): void {
    config(['trik.features.media' => 'none']);
    customerSends($this->number, ['type' => 'image', 'image' => ['id' => 'img-1']]);
    expect($this->fake->downloads)->toBe([])
        ->and(inboxMessages($this->headers, $this->conversation)[0]['attachment']['status'])->toBe('not_downloaded');
    inboxReply($this->headers, $this->conversation, ['type' => 'reaction', 'reaction' => ['message_id' => inboxMessages($this->headers, $this->conversation)[0]['id'], 'emoji' => '👍']])
        ->assertStatus(422)->assertJsonPath('code', 'feature-disabled');
});

it('shows locations, contact cards, reactions, button replies and quoted messages', function (): void {
    $first = customerSends($this->number, ['type' => 'text', 'text' => ['body' => 'عايز المقاس M']]);
    customerSends($this->number, ['type' => 'location', 'location' => ['latitude' => 30.0444, 'longitude' => 31.2357, 'name' => 'التحرير', 'address' => 'وسط البلد']]);
    customerSends($this->number, ['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'أحمد'], 'phones' => [['phone' => '+20 100 123 4567', 'wa_id' => '201001234567', 'type' => 'CELL']]]]]);
    customerSends($this->number, ['type' => 'reaction', 'reaction' => ['message_id' => $first, 'emoji' => '❤️']]);
    customerSends($this->number, ['type' => 'interactive', 'context' => ['id' => $first], 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'size_m', 'title' => 'M', 'description' => 'متوسط']]]);

    [$listReply, $reaction, $contacts, $location] = array_slice(inboxMessages($this->headers, $this->conversation), 0, 4);
    expect($location['content']['location'])->toMatchArray(['latitude' => 30.0444, 'longitude' => 31.2357, 'name' => 'التحرير'])
        ->and($contacts['content']['contacts'][0]['name'])->toBe('أحمد')
        ->and($contacts['content']['contacts'][0]['phones'][0]['phone'])->toBe('201001234567')
        ->and($reaction['content']['reaction']['emoji'])->toBe('❤️')
        ->and($reaction['quoted'])->toMatchArray(['provider_message_id' => $first, 'preview' => 'عايز المقاس M', 'direction' => 'in'])
        ->and($listReply['content']['reply'])->toBe(['id' => 'size_m', 'title' => 'M', 'description' => 'متوسط'])
        ->and($listReply['quoted']['provider_message_id'])->toBe($first);

    // a role without contacts.pii.view sees shared phone numbers masked, like the customer's own
    $agent = teammate($this->ws, WorkspaceRole::ReadOnly);
    $masked = collect(inboxMessages($agent['headers'], $this->conversation))->firstWhere('type', 'contacts');
    expect($masked['content']['contacts'][0]['phones'][0]['phone'])->not->toBe('201001234567');
});

it('sends an uploaded file once it is clean, uploading it to the provider once per number', function (): void {
    $file = inboxAs([...$this->headers, 'Idempotency-Key' => 'u1'])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('menu.png', base64_decode(PNG_1PX))], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $sent = inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $file, 'caption' => 'المنيو']])->assertAccepted()->json('data');
    expect($sent['attachment'])->toMatchArray(['id' => $file, 'kind' => 'image'])
        ->and($this->fake->uploads)->toHaveCount(1)
        ->and($this->fake->uploads[0])->toMatchArray(['mime' => 'image/png', 'filename' => 'menu.png'])
        ->and(end($this->fake->sent)['message']->mediaId)->toBe($this->fake->uploads[0]['id']);

    // sent again: the provider already has it
    inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $file]])->assertAccepted();
    expect($this->fake->uploads)->toHaveCount(1);

    // after sending, teammates can see it
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/media/{$file}")->assertOk();
});

it('refuses to send an infected file, another person\'s unsent upload, or another workspace\'s file', function (): void {
    $virus = inboxAs([...$this->headers, 'Idempotency-Key' => 'v1'])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('v.txt', FakeScanner::EICAR)], ['Accept' => 'application/json'])->json('data.id');
    inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $virus]])->assertStatus(409)->assertJsonPath('code', 'media-quarantined');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $mine = inboxAs([...$agent['headers'], 'Idempotency-Key' => 'a1'])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('a.png', base64_decode(PNG_1PX))], ['Accept' => 'application/json'])->json('data.id');
    inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $mine]])->assertStatus(422);

    $other = inboxWithConversation('Other Inbox', '201099999999');
    $theirs = inboxAs([...$other['headers'], 'Idempotency-Key' => 'o1'])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('o.png', base64_decode(PNG_1PX))], ['Accept' => 'application/json'])->json('data.id');
    inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $theirs]])->assertStatus(422);
    expect($this->fake->uploads)->toBe([]);
});

it('waits for the scan before sending, and fails the message if the scan never ends', function (): void {
    Queue::fake([ScanMedia::class]);
    $file = inboxAs([...$this->headers, 'Idempotency-Key' => 'p1'])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->json('data.id');
    Queue::fake([SendOutgoingMessage::class]);
    $id = inboxReply($this->headers, $this->conversation, ['type' => 'media', 'media' => ['file_id' => $file]])->assertAccepted()->json('data.id');

    $job = Queue::pushed(SendOutgoingMessage::class)->first();
    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    Queue::assertPushed(SendOutgoingMessage::class, 2); // put back, still pending
    expect($this->fake->uploads)->toBe([]);

    $this->travel(16)->minutes();
    DB::table('media_files')->where('id', $file)->update(['created_at' => now()->subMinutes(16)]);
    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    expect(inWs($this->ws, fn () => Message::query()->find($id)?->status->value))->toBe('failed');
});

it('sends reactions and quoted replies to the customer\'s messages only', function (): void {
    $wamid = customerSends($this->number, ['type' => 'text', 'text' => ['body' => 'فين الأوردر؟']]);
    $theirs = inboxMessages($this->headers, $this->conversation)[0]['id'];

    inboxReply($this->headers, $this->conversation, ['type' => 'reaction', 'reaction' => ['message_id' => $theirs, 'emoji' => '👍']])->assertAccepted();
    expect(end($this->fake->sent)['message'])->toBeInstanceOf(ReactionMessage::class)
        ->and(end($this->fake->sent)['message']->messageId)->toBe($wamid);

    $sent = inboxReply($this->headers, $this->conversation, ['type' => 'text', 'text' => 'في الطريق', 'reply_to_message_id' => $theirs])->assertAccepted()->json('data');
    expect(end($this->fake->sent)['reply_to'])->toBe($wamid)
        ->and($sent['quoted']['id'])->toBe($theirs);

    $other = inboxWithConversation('Other Inbox', '201099999999');
    $foreign = inboxMessages($other['headers'], $other['conversation'])[0]['id'];
    inboxReply($this->headers, $this->conversation, ['type' => 'reaction', 'reaction' => ['message_id' => $foreign, 'emoji' => '👍']])->assertStatus(422);
    inboxReply($this->headers, $this->conversation, ['type' => 'reaction', 'reaction' => ['message_id' => $theirs, 'emoji' => 'lol']])->assertStatus(422);
});

it('sends lists and link buttons, and keeps them inside the 24-hour window', function (): void {
    inboxReply($this->headers, $this->conversation, ['type' => 'list', 'body' => 'اختار المقاس', 'list' => ['button' => 'المقاسات', 'sections' => [['rows' => [['id' => 'size_m', 'title' => 'M'], ['id' => 'size_l', 'title' => 'L']]]]]])->assertAccepted();
    inboxReply($this->headers, $this->conversation, ['type' => 'cta_url', 'body' => 'تتبع شحنتك', 'cta' => ['text' => 'تتبع', 'url' => 'https://track.example.com/1']])->assertAccepted();
    inboxReply($this->headers, $this->conversation, ['type' => 'cta_url', 'body' => 'x', 'cta' => ['text' => 'Go', 'url' => 'http://insecure.example.com']])->assertStatus(422);
    inboxReply($this->headers, $this->conversation, ['type' => 'buttons', 'body' => 'x', 'buttons' => ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D']])->assertStatus(422);

    config(['trik.features.interactive_messages' => 'none']);
    inboxReply($this->headers, $this->conversation, ['type' => 'cta_url', 'body' => 'x', 'cta' => ['text' => 'Go', 'url' => 'https://example.com']])
        ->assertStatus(422)->assertJsonPath('code', 'feature-disabled');
    config(['trik.features.interactive_messages' => 'all']);

    $closed = inboxWithConversation('Closed Window', '201055555555', minutesAgo: 25 * 60);
    inboxReply($closed['headers'], $closed['conversation'], ['type' => 'list', 'body' => 'x', 'list' => ['button' => 'b', 'sections' => [['rows' => [['id' => 'a', 'title' => 'A']]]]]])
        ->assertStatus(409)->assertJsonPath('code', 'window-closed');
});

it('sends product cards from the catalogue: a Meta catalogue card, or a link button without one', function (): void {
    [$product, $noLink] = inWs($this->ws, function (): array {
        $store = (string) Str::uuid();
        DB::table('commerce_stores')->insert(['id' => $store, 'workspace_id' => $this->ws, 'platform' => 'custom', 'shop_domain' => 'shop.example.com', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        foreach ($ids as $i => $id) {
            DB::table('commerce_products')->insert(['id' => $id, 'workspace_id' => $this->ws, 'store_id' => $store, 'external_id' => "P{$i}", 'title' => 'فستان كتان', 'sku' => "SKU-{$i}",
                'price' => 45000, 'currency' => 'EGP', 'image_url' => 'https://cdn.example.com/p.jpg', 'url' => $i === 0 ? 'https://shop.example.com/p' : null, 'source_updated_at' => now()]);
        }

        return $ids;
    });

    inboxReply($this->headers, $this->conversation, ['type' => 'product', 'product' => ['product_id' => $product]])->assertAccepted();
    $card = end($this->fake->sent)['message'];
    expect($card)->toBeInstanceOf(CtaUrlMessage::class)
        ->and($card->url)->toBe('https://shop.example.com/p')
        ->and($card->headerImage)->toBe('https://cdn.example.com/p.jpg')
        ->and($card->body)->toContain('فستان كتان')->toContain('450');
    // without selling in chat (WP23): no link and no catalogue means nothing to send (with it, an "Add to cart" card and list)
    config(['trik.features.chat_commerce' => 'none']);
    inboxReply($this->headers, $this->conversation, ['type' => 'product', 'product' => ['product_id' => $noLink]])->assertStatus(422)->assertJsonPath('code', 'product-has-no-link');
    inboxReply($this->headers, $this->conversation, ['type' => 'products', 'body' => 'الجديد', 'header' => 'وصل حديثاً', 'products' => ['product_ids' => [$product]]])
        ->assertStatus(422)->assertJsonPath('code', 'catalog-not-connected');
    config(['trik.features.chat_commerce' => 'all']);

    inboxAs($this->headers)->patchJson("/v1/whatsapp/numbers/{$this->number->id}", ['catalog_id' => '1234567890'])->assertOk()->assertJsonPath('data.catalog_id', '1234567890');
    inboxAs($this->headers)->patchJson("/v1/whatsapp/numbers/{$this->number->id}", ['catalog_id' => '12ab'])->assertStatus(422);
    inboxReply($this->headers, $this->conversation, ['type' => 'products', 'body' => 'الجديد', 'header' => 'وصل حديثاً', 'products' => ['product_ids' => [$product, $noLink]]])->assertAccepted();
    expect(end($this->fake->sent)['message']->sections[0]['products'])->toBe(['SKU-0', 'SKU-1']);

    inboxReply($this->headers, $this->conversation, ['type' => 'product', 'product' => ['product_id' => (string) Str::uuid()]])->assertStatus(422);
});
