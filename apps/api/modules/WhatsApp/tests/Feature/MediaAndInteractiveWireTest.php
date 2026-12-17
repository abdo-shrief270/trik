<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\WhatsApp\Application\Exceptions\MediaTooLarge;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\CtaUrlMessage;
use Modules\WhatsApp\Domain\Messages\ListMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\ProductListMessage;
use Modules\WhatsApp\Domain\Messages\ProductMessage;
use Modules\WhatsApp\Domain\Messages\ReactionMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Tests\Fixtures\ProviderFixture;

beforeEach(fn () => Http::preventStrayRequests());

dataset('cloud providers', ['360dialog', 'meta_cloud']);

it('uploads a file to the provider as multipart and returns its media id', function (string $provider): void {
    $id = ProviderFixture::for($provider)->adapter()->uploadMedia('application/pdf', 'فاتورة.pdf', "%PDF-1.4\n%%EOF");

    expect($id)->toBe('media-up-1');
    $url = $provider === '360dialog' ? 'https://waba-v2.360dialog.io/media' : 'https://graph.facebook.com/v24.0/PNID-1/media';
    Http::assertSent(fn (Request $r): bool => $r->url() === $url
        && collect($r->data())->contains(fn (array $part): bool => $part['name'] === 'messaging_product' && $part['contents'] === 'whatsapp')
        && collect($r->data())->contains(fn (array $part): bool => $part['name'] === 'file' && $part['filename'] === 'فاتورة.pdf'));
})->with('cloud providers');

it('sends a stored file by its provider media id, with a document\'s filename', function (string $provider): void {
    ProviderFixture::for($provider)->adapter()->send(PhoneNumber::fromString('01012345678'),
        (new MediaMessage('document', fileId: '0198f000-0000-7000-8000-000000000001', caption: 'الفاتورة'))->withMediaId('media-up-1', 'document', 'invoice.pdf'));

    Http::assertSent(fn (Request $r): bool => $r['type'] === 'document'
        && $r['document'] == ['id' => 'media-up-1', 'caption' => 'الفاتورة', 'filename' => 'invoice.pdf']);
})->with('cloud providers');

it('refuses a file over the limit before and after downloading it', function (): void {
    Http::fake([
        'graph.facebook.com/v24.0/big-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/x?mid=2', 'mime_type' => 'video/mp4', 'file_size' => 20_000_000, 'id' => 'big-1']),
        'graph.facebook.com/v24.0/liar-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/x?mid=3', 'mime_type' => 'image/jpeg', 'id' => 'liar-1']),
        'lookaside.fbsbx.com/*' => Http::response(str_repeat('a', 2048), 200, ['Content-Type' => 'image/jpeg']),
    ]);
    $adapter = ProviderFixture::for('meta_cloud')->adapter();

    expect(fn () => $adapter->downloadMedia('big-1', 16 * 1024 * 1024))->toThrow(MediaTooLarge::class);
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'mid=2'));
    expect(fn () => $adapter->downloadMedia('liar-1', 1024))->toThrow(MediaTooLarge::class);
    expect(fn () => $adapter->downloadMedia('../../PNID-1/messages'))->toThrow(ProviderRequestFailed::class);
});

it('streams a download to a temporary file instead of holding it in memory', function (string $provider): void {
    $file = ProviderFixture::for($provider)->adapter()->downloadMedia('media-1', 1024 * 1024);

    expect($file->path)->not->toBeNull()->and($file->contents)->toBe('')->and($file->size())->toBeGreaterThan(0)
        ->and(is_file((string) $file->path))->toBeTrue();
    @unlink((string) $file->path);
})->with('cloud providers');

it('fetches Meta media only from Meta\'s media host over https, never with the token anywhere else', function (string $url): void {
    Http::fake(['graph.facebook.com/v24.0/odd-1' => Http::response(['url' => $url, 'mime_type' => 'image/jpeg', 'file_size' => 10, 'id' => 'odd-1'])]);

    expect(fn () => ProviderFixture::for('meta_cloud')->adapter()->downloadMedia('odd-1', 1024))
        ->toThrow(fn (ProviderRequestFailed $e) => expect($e->retryable)->toBeFalse());
    Http::assertSentCount(1); // the lookup only
})->with([
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
    'another host' => 'https://evil.example.com/x?mid=1',
    'a look-alike host' => 'https://lookaside.fbsbx.com.evil.example/x',
    'plain http on Meta' => 'http://lookaside.fbsbx.com/x?mid=1',
    'an explicit port' => 'https://lookaside.fbsbx.com:8443/x',
]);

it('reports an expired media id as permanent, an outage as retryable', function (): void {
    Http::fake([
        'graph.facebook.com/v24.0/gone-1' => Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400),
        'graph.facebook.com/v24.0/busy-1' => Http::response(['error' => ['message' => 'Service unavailable', 'code' => 2]], 503),
    ]);
    $adapter = ProviderFixture::for('meta_cloud')->adapter();

    try {
        $adapter->downloadMedia('gone-1');
    } catch (ProviderRequestFailed $e) {
        expect($e->retryable)->toBeFalse();
    }
    try {
        $adapter->downloadMedia('busy-1');
    } catch (ProviderRequestFailed $e) {
        expect($e->retryable)->toBeTrue();
    }
});

it('builds lists, link buttons, product cards and reactions in the Cloud API shape', function (): void {
    $adapter = ProviderFixture::for('meta_cloud')->adapter();
    $to = PhoneNumber::fromString('01012345678');

    $adapter->send($to, new ListMessage('اختار المقاس', 'المقاسات', [['title' => 'مقاسات', 'rows' => [['id' => 'size_m', 'title' => 'M', 'description' => 'متوسط']]]], header: 'التيشيرت', footer: 'Trik'));
    Http::assertSent(fn (Request $r): bool => ($r['interactive']['type'] ?? null) === 'list'
        && $r['interactive']['action']['button'] === 'المقاسات'
        && $r['interactive']['action']['sections'][0]['rows'][0] === ['id' => 'size_m', 'title' => 'M', 'description' => 'متوسط']
        && $r['interactive']['header'] === ['type' => 'text', 'text' => 'التيشيرت']
        && $r['interactive']['footer'] === ['text' => 'Trik']);

    $adapter->send($to, new CtaUrlMessage('تتبع شحنتك', 'تتبع', 'https://track.example.com/1', headerImage: 'https://cdn.example.com/p.jpg'));
    Http::assertSent(fn (Request $r): bool => ($r['interactive']['type'] ?? null) === 'cta_url'
        && $r['interactive']['action'] === ['name' => 'cta_url', 'parameters' => ['display_text' => 'تتبع', 'url' => 'https://track.example.com/1']]
        && $r['interactive']['header'] === ['type' => 'image', 'image' => ['link' => 'https://cdn.example.com/p.jpg']]);

    $adapter->send($to, new ProductMessage('123456', 'SKU-1', body: 'متوفر'));
    Http::assertSent(fn (Request $r): bool => ($r['interactive']['type'] ?? null) === 'product'
        && $r['interactive']['action'] === ['catalog_id' => '123456', 'product_retailer_id' => 'SKU-1']);

    $adapter->send($to, new ProductListMessage('123456', 'الجديد', 'اختار', [['title' => 'منتجات', 'products' => ['SKU-1', 'SKU-2']]]));
    Http::assertSent(fn (Request $r): bool => ($r['interactive']['type'] ?? null) === 'product_list'
        && $r['interactive']['action']['sections'][0]['product_items'] === [['product_retailer_id' => 'SKU-1'], ['product_retailer_id' => 'SKU-2']]);

    $adapter->send($to, new ReactionMessage('wamid.IN1', '👍'));
    Http::assertSent(fn (Request $r): bool => $r['type'] === 'reaction' && $r['reaction'] === ['message_id' => 'wamid.IN1', 'emoji' => '👍']);
});

it('checks WhatsApp\'s limits on interactive messages before sending', function (): void {
    foreach ([
        'four buttons' => fn () => fn () => new ButtonsMessage('x', ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D']),
        'long button title' => fn () => fn () => new ButtonsMessage('x', ['a' => str_repeat('a', 21)]),
        'duplicate titles' => fn () => fn () => new ButtonsMessage('x', ['a' => 'نعم', 'b' => 'نعم']),
        'long buttons body' => fn () => fn () => new ButtonsMessage(str_repeat('a', 1025), ['a' => 'A']),
        'eleven rows' => fn () => fn () => new ListMessage('x', 'b', [['title' => 's1', 'rows' => array_map(fn ($i) => ['id' => "r{$i}", 'title' => "R{$i}"], range(1, 6))], ['title' => 's2', 'rows' => array_map(fn ($i) => ['id' => "q{$i}", 'title' => "Q{$i}"], range(1, 5))]]),
        'duplicate row ids' => fn () => fn () => new ListMessage('x', 'b', [['rows' => [['id' => 'a', 'title' => 'A'], ['id' => 'a', 'title' => 'B']]]]),
        'untitled sections' => fn () => fn () => new ListMessage('x', 'b', [['rows' => [['id' => 'a', 'title' => 'A']]], ['rows' => [['id' => 'b', 'title' => 'B']]]]),
        'long row title' => fn () => fn () => new ListMessage('x', 'b', [['rows' => [['id' => 'a', 'title' => str_repeat('a', 25)]]]]),
        'http link' => fn () => fn () => new CtaUrlMessage('x', 'Go', 'http://example.com'),
        'javascript link' => fn () => fn () => new CtaUrlMessage('x', 'Go', 'javascript:alert(1)'),
        'long link text' => fn () => fn () => new CtaUrlMessage('x', str_repeat('a', 21), 'https://example.com'),
        'thirty-one products' => fn () => fn () => new ProductListMessage('1', 'h', 'b', [['title' => 's', 'products' => array_map(fn ($i) => "SKU{$i}", range(1, 31))]]),
        'two emojis' => fn () => fn () => new ReactionMessage('wamid.1', '👍👍'),
        'text as emoji' => fn () => fn () => new ReactionMessage('wamid.1', 'ok'),
        'media without source' => fn () => fn () => new MediaMessage('image'),
        'media with two sources' => fn () => fn () => new MediaMessage('image', link: 'https://example.com/a.jpg', mediaId: 'm1'),
    ] as $case => $build) {
        expect($build(), $case)->toThrow(InvalidArgumentException::class);
    }
});
