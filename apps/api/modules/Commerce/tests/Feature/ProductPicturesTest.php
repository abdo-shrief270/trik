<?php

declare(strict_types=1);

use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Sharding\Catalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Catalog\PictureThumbnail;
use Modules\Commerce\Application\Catalog\ProductPictures;
use Modules\Commerce\Application\Catalog\UnreadablePicture;
use Modules\Commerce\Application\Jobs\FetchProductPictures;

/* Products' pictures through Trik (#112): only what the store gave, checked, small, kept, and never another shop's. */

beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all', 'trik.features.media' => 'all']);
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34'], 'inside.example' => ['10.0.0.5'], 'meta.example' => ['169.254.169.254']]));
    $this->owner = ownerWithWorkspace('Picture Store');
    $this->ws = $this->owner['workspace'];
});

function picture(int $width = 640, int $height = 480, string $as = 'png'): string
{
    $im = imagecreatetruecolor($width, $height);
    imagefilledrectangle($im, 0, 0, $width, $height, (int) imagecolorallocate($im, 200, 60, 90));
    ob_start();
    $as === 'png' ? imagepng($im) : imagejpeg($im);

    return (string) ob_get_clean();
}

function storeProduct(string $ws, ?string $url): string
{
    $id = (string) Str::uuid7();
    inWs($ws, function () use ($ws, $id, $url): void {
        $store = DB::table('commerce_stores')->where('workspace_id', $ws)->value('id');
        if ($store === null) {
            $store = (string) Str::uuid7();
            DB::table('commerce_stores')->insert(['id' => $store, 'workspace_id' => $ws, 'platform' => 'custom', 'shop_domain' => 'shop-'.Str::random(8), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('commerce_products')->insert(['id' => $id, 'workspace_id' => $ws, 'store_id' => $store, 'source' => 'store', 'external_id' => $id, 'title' => 'فستان', 'status' => 'active', 'price' => 1000, 'currency' => 'EGP',
            'image_url' => $url, 'variants' => '[]', 'source_updated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    });

    return $id;
}

function pictures(array $headers, string ...$ids): TestResponse
{
    return inboxAs($headers)->getJson('/v1/catalog/pictures?ids='.implode(',', $ids));
}

it('fetches a store\'s picture once, makes it small and keeps it', function (): void {
    Http::fake(['*' => Http::response(picture(1200, 800), 200, ['Content-Type' => 'image/png'])]);
    $id = storeProduct($this->ws, 'https://cdn.shopify.com/s/files/1/dress.png?v=5');
    pictures($this->owner['headers'], $id)->assertOk()->assertJsonPath("data.{$id}.state", 'pending'); // the queue runs at once in tests

    $src = pictures($this->owner['headers'], $id)->assertOk()->assertJsonPath("data.{$id}.state", 'ready')->json("data.{$id}.src");
    expect($src)->toStartWith('data:image/')->and(strlen($src))->toBeLessThan(20000);
    [, $bytes] = explode(',', $src);
    expect(array_slice((array) getimagesizefromstring((string) base64_decode($bytes, true)), 0, 2))->toBe([168, 168]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($r): bool => $r->url() === 'https://cdn.shopify.com/s/files/1/dress.png?v=5&width=336' && ! $r->hasHeader('Cookie') && ! $r->hasHeader('Referer'));

    // another address in the store: another picture
    inWs($this->ws, fn () => DB::table('commerce_products')->where('id', $id)->update(['image_url' => 'https://shop.example/new.png']));
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'pending');
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'ready');
    Http::assertSentCount(2);
});

it('never calls inside, never follows there, and doesn\'t try again for hours', function (string $url, ?array $answer, string $reason): void {
    Http::fake([...($answer === null ? [] : ['shop.example/*' => $answer === [] ? fn () => throw new ConnectionException('timed out') : Http::response(...$answer)]), '*' => Http::response(picture())]);
    $id = storeProduct($this->ws, $url);
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'pending');
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}", ['state' => 'none', 'src' => null]);
    expect(inWs($this->ws, fn () => DB::table('commerce_product_pictures')->where('product_id', $id)->value('reason')))->toBe($reason);
    Http::assertNotSent(fn ($r): bool => str_contains($r->url(), 'inside.example') || str_contains($r->url(), 'meta.example') || str_contains($r->url(), '127.0.0.1'));
    $this->travel(7)->hours();
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'pending');
})->with([
    'a private address' => ['https://inside.example/a.png', null, 'unsafe-address'],
    'the cloud\'s metadata' => ['https://meta.example/latest/meta-data', null, 'unsafe-address'],
    'an IP' => ['https://127.0.0.1/a.png', null, 'unsafe-address'],
    'http' => ['http://shop.example/a.png', null, 'unsafe-address'],
    'a redirect inside' => ['https://shop.example/a.png', ['', 302, ['Location' => 'https://inside.example/a.png']], 'unsafe-address'],
    'a page' => ['https://shop.example/a.png', ['<html>hi</html>', 200, ['Content-Type' => 'image/png']], 'not-a-picture'],
    'an svg' => ['https://shop.example/a.svg', ['<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>', 200, ['Content-Type' => 'image/svg+xml']], 'not-a-picture'],
    'an error' => ['https://shop.example/a.png', ['no', 404], 'http-404'],
    'nobody there' => ['https://shop.example/a.png', [], 'not-reached'],
]);

it('stops at a size, in bytes and in pixels', function (): void {
    config(['commerce.pictures.max_bytes' => 5000]);
    Http::fake(['*' => Http::response(str_repeat('x', 5001))]);
    $id = storeProduct($this->ws, 'https://shop.example/a.png');
    pictures($this->owner['headers'], $id);
    expect(inWs($this->ws, fn () => DB::table('commerce_product_pictures')->value('reason')))->toBe('too-large');

    // a small file that says it is 30,000 pixels wide is refused by its header, before it is decoded
    $bomb = picture(2, 2);
    $bomb = substr($bomb, 0, 16).pack('N', 30000).pack('N', 30000).substr($bomb, 24);
    expect(fn () => PictureThumbnail::of($bomb))->toThrow(UnreadablePicture::class, 'too-many-pixels');
});

it('doesn\'t spend an hour or gigabytes on a small file made for it', function (): void {
    // a progressive JPEG whose last pass is there again and again: 10 MB of them take most of an hour, and nothing can stop it
    $im = imagecreatetruecolor(400, 400);
    imageinterlace($im, true);
    ob_start();
    imagejpeg($im);
    $jpeg = (string) ob_get_clean();
    expect(PictureThumbnail::of($jpeg)['bytes'])->not->toBe('');
    $last = substr($jpeg, (int) strrpos($jpeg, "\xFF\xDA"), -2);
    expect(fn () => PictureThumbnail::of(substr($jpeg, 0, -2).str_repeat($last, 200)."\xFF\xD9"))->toThrow(UnreadablePicture::class, 'too-many-passes');

    // text packed into a PNG (libpng unpacks 8 MB of every 8 KB, up to a thousand of them): left out before it is decoded
    $text = "k\0\0".gzcompress(str_repeat('a', 7_900_000), 9);
    $part = pack('N', strlen($text)).'zTXt'.$text.pack('N', crc32('zTXt'.$text));
    $png = picture();
    $most = fn (): int => (int) preg_replace('/\D+/', '', (string) collect(file('/proc/self/status') ?: [])->first(fn (string $l): bool => str_starts_with($l, 'VmHWM'))); // KB, the C library's too
    $before = $most();
    expect(PictureThumbnail::of(substr($png, 0, 33).str_repeat($part, 40).substr($png, 33)))->toEqual(PictureThumbnail::of($png))->and($most() - $before)->toBeLessThan(100_000);
});

it('doesn\'t wait for a silent site picture by picture, and one job at a time fetches', function (): void {
    $asked = 0;
    Http::fake(['*' => function () use (&$asked): void {
        $asked++;
        throw new ConnectionException('timed out');
    }]);
    $ids = array_map(fn (int $n): string => storeProduct($this->ws, "https://shop.example/{$n}.png"), range(1, 5));
    pictures($this->owner['headers'], ...$ids)->assertOk();
    expect($asked)->toBe(1)->and(inWs($this->ws, fn () => DB::table('commerce_product_pictures')->pluck('reason')->unique()->all()))->toBe(['not-reached']);
    $this->travel(61)->minutes(); // a site that was down for a moment isn't without pictures for the day
    pictures($this->owner['headers'], ...$ids)->assertJsonPath("data.{$ids[0]}.state", 'pending');
    expect($asked)->toBe(2);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(picture())]);
    $id = storeProduct($this->ws, 'https://other.example/a.png');
    $turn = Cache::lock('product-pictures:turn', 10);
    $turn->get();
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'pending');
    Http::assertNothingSent();
    $turn->release();
    $this->travel(2)->minutes();
    pictures($this->owner['headers'], $id);
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'ready');
});

it('doesn\'t go back to a picture that took the worker down, and keeps an old one whose refresh fails', function (): void {
    $asked = 0;
    Http::fake(['*' => function () use (&$asked): void {
        $asked++;
        throw new Error('killed');
    }]);
    $id = storeProduct($this->ws, 'https://shop.example/a.png');
    expect(fn () => inWs($this->ws, fn () => app(ProductPictures::class)->fetch($id)))->toThrow(Error::class);
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'pending');
    $this->travel(2)->minutes();
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'none');
    expect($asked)->toBe(1);

    $this->travel(7)->hours();
    Http::swap(new Factory);
    Http::fakeSequence()->push(picture())->push('gone', 404);
    pictures($this->owner['headers'], $id);
    $this->travel(31)->days();
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'ready');
    pictures($this->owner['headers'], $id)->assertJsonPath("data.{$id}.state", 'ready');
    Http::assertSentCount(2); // the failed refresh isn't tried at every look
});

it('shows a built-in product\'s own file, never an address somebody typed', function (): void {
    Storage::fake('media');
    Http::fake();
    $file = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'up'])->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent('a.jpg', picture(300, 300, 'jpeg'))], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $make = fn (array $extra): string => inboxAs([...$this->owner['headers'], 'Idempotency-Key' => Str::random(8)])->postJson('/v1/catalog/products', ['title' => 'طرحة', 'price' => 100, ...$extra])->assertCreated()->json('data.id');
    $own = $make(['media_id' => $file]);
    $typed = $make(['image_url' => 'https://shop.example/a.png']);
    pictures($this->owner['headers'], $own, $typed)->assertJsonPath("data.{$own}.state", 'pending')->assertJsonPath("data.{$typed}.state", 'none');
    pictures($this->owner['headers'], $own)->assertJsonPath("data.{$own}.state", 'ready');
    Http::assertNothingSent();
});

it('says nothing of another workspace\'s products and takes only ids', function (): void {
    Queue::fake();
    $id = storeProduct($this->ws, 'https://shop.example/a.png');
    $other = ownerWithWorkspace('Other');
    pictures($other['headers'], $id)->assertOk()->assertJsonPath("data.{$id}", ['state' => 'none', 'src' => null]);
    Queue::assertNothingPushed();
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/pictures?ids=https://evil.example/a.png')->assertStatus(422);
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/pictures?ids='.implode(',', array_map(fn (): string => (string) Str::uuid7(), range(1, 21))))->assertStatus(422);
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/pictures?ids='.str_repeat('-', 36))->assertStatus(422); // not an id, and not a database error
    config(['trik.features.chat_commerce' => 'none']);
    pictures($this->owner['headers'], $id)->assertNotFound();
});

it('never calls outside from the System Lab, and one workspace can\'t fill the queue', function (): void {
    Queue::fake();
    config(['commerce.pictures.per_minute' => 1]);
    $ids = [storeProduct($this->ws, 'https://shop.example/a.png'), storeProduct($this->ws, 'https://shop.example/b.png')];
    pictures($this->owner['headers'], ...$ids)->assertOk();
    Queue::assertPushed(FetchProductPictures::class, fn (FetchProductPictures $job): bool => $job->productIds === [$ids[0]]);
    pictures($this->owner['headers'], ...$ids)->assertOk(); // asked again while it waits: nothing more is queued
    Queue::assertPushed(FetchProductPictures::class, 1);
    Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
    shardOf($this->ws)->table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]); // its shard's copy (ShardMirror's work)
    pictures($this->owner['headers'], ...$ids)->assertJsonPath("data.{$ids[0]}.state", 'none');
});

/** A phone's JPEG: red top left, green top right, blue bottom left, white bottom right, stored turned as $orientation says. */
function phonePhoto(int $orientation, bool $bigEndian = false, string $before = ''): string
{
    // where each corner of the upright picture sits in the stored one (EXIF 2.32, 4.6.4: what row 0 and column 0 are)
    $corners = [1 => 'RGBW', 2 => 'GRWB', 3 => 'WBGR', 4 => 'BWRG', 5 => 'RBGW', 6 => 'GWRB', 7 => 'WGBR', 8 => 'BRWG'][$orientation];
    $im = imagecreatetruecolor(400, 400);
    foreach (str_split($corners) as $i => $c) {
        [$r, $g, $b] = ['R' => [220, 0, 0], 'G' => [0, 200, 0], 'B' => [0, 0, 220], 'W' => [255, 255, 255]][$c];
        imagefilledrectangle($im, ($i % 2) * 200, intdiv($i, 2) * 200, ($i % 2) * 200 + 199, intdiv($i, 2) * 200 + 199, (int) imagecolorallocate($im, $r, $g, $b));
    }
    ob_start();
    imagejpeg($im, null, 95);
    $jpeg = (string) ob_get_clean();
    [$s, $l] = $bigEndian ? ['n', 'N'] : ['v', 'V'];
    $tiff = ($bigEndian ? 'MM' : 'II').pack($s, 42).pack($l, 8).pack($s, 2)
        .pack($s, 0x010F).pack($s, 2).pack($l, 4).'abc'."\0"
        .pack($s, 0x0112).pack($s, 3).pack($l, 1).pack($s, $orientation).pack($s, 0).pack($l, 0);
    $exif = "Exif\0\0".$tiff;

    return substr($jpeg, 0, 2).$before."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

/** @return string the colours of a thumbnail's corners, row by row */
function cornersOf(string $thumbnail): string
{
    $im = imagecreatefromstring($thumbnail);
    $out = '';
    foreach ([[40, 40], [128, 40], [40, 128], [128, 128]] as [$x, $y]) {
        $c = imagecolorsforindex($im, (int) imagecolorat($im, $x, $y));
        $out .= match (true) {
            $c['red'] > 150 && $c['green'] > 150 => 'W', $c['red'] > 150 => 'R', $c['green'] > 130 => 'G', default => 'B',
        };
    }

    return $out;
}

it('shows a phone\'s photo the way it was taken', function (int $orientation): void {
    expect(cornersOf(PictureThumbnail::of(phonePhoto($orientation))['bytes']))->toBe('RGBW')
        ->and(cornersOf(PictureThumbnail::of(phonePhoto($orientation, bigEndian: true, before: "\xFF\xE0".pack('n', 7).'JFIF!'))['bytes']))->toBe('RGBW');
})->with(range(1, 8));

it('leaves a photo as it is when its turn can\'t be read, and never reads past what is there', function (): void {
    $photo = phonePhoto(6);
    $exif = (int) strpos($photo, "Exif\0\0");
    $as = 'GWRB'; // as stored
    $broken = [
        'the number is 9' => str_replace(pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6), pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 9), $photo),
        'the list is far outside' => substr_replace($photo, pack('V', 0xFFFFFFF0), $exif + 10, 4),
        'the list says it is endless' => substr_replace(str_replace(pack('v', 0x0112), pack('v', 0x0113), $photo), pack('v', 0xFFFF), $exif + 14, 2),
        'hundreds of segments come first' => phonePhoto(6, before: str_repeat("\xFF\xE2".pack('n', 3).'x', 300)),
    ];
    foreach ($broken as $what => $bytes) {
        expect(cornersOf(PictureThumbnail::of($bytes)['bytes']))->toBe($as, $what);
    }
});
