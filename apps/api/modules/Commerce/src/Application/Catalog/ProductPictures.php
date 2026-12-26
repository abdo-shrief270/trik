<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Commerce\Application\Jobs\FetchProductPicture;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaStatus;
use stdClass;

/**
 * Products' pictures brought through Trik (#112): the app's pages load nothing from a shop's own site (its security policy, and
 * a customer's shop shouldn't learn who looks at it), so Trik fetches the picture once, on the queue, and keeps a small one.
 *
 *  - **Not a proxy:** nobody sends an address. A product of the workspace is asked for (row-level security), and only the
 *    address its store gave with it is fetched; a built-in product shows the picture from the shop's own files, never a link
 *    somebody typed.
 *  - **Not a way in:** SafeUrl checks every hop (https, a public address, the connection pinned to it), the answer is cut at
 *    a size, and what arrives is read by its bytes, measured before it is decoded, and drawn again (PictureThumbnail): no
 *    byte of the original reaches a browser.
 *  - **Kept** per product under row-level security, gone with the product; another address in the store makes a new one. What
 *    couldn't be read isn't tried again for some hours.
 *
 * Call inside the workspace.
 */
final class ProductPictures
{
    public const int MAX_IDS = 20;

    public function __construct(private readonly SafeUrl $safe, private readonly MediaLibrary $media, private readonly TenantContext $tenant) {}

    /**
     * The pictures of these products, two queries for all; missing ones are asked for on the queue. A product of another
     * workspace, or one that doesn't exist, reads `none`.
     *
     * @param  list<string>  $ids
     * @return array<string, array{state: 'ready'|'pending'|'none', src: string|null}>
     */
    public function of(array $ids): array
    {
        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_IDS);
        $sources = $this->sources($ids);
        $kept = $sources === [] ? collect() : DB::table('commerce_product_pictures')->whereIn('product_id', array_keys($sources))
            ->get(['product_id', 'source_key', 'status', 'mime', 'retry_at', 'fetched_at', DB::raw("encode(body, 'base64') as body")])->keyBy('product_id');

        $out = [];
        foreach ($ids as $id) {
            $source = $sources[$id] ?? null;
            if ($source === null) {
                $out[$id] = ['state' => 'none', 'src' => null];

                continue;
            }
            /** @var stdClass|null $row */
            $row = $kept->get($id);
            $current = $row !== null && trim((string) $row->source_key) === self::key($source);
            if ($current && $row->status === 'ready') {
                // PostgreSQL breaks base64 into lines
                $out[$id] = ['state' => 'ready', 'src' => 'data:'.$row->mime.';base64,'.str_replace("\n", '', (string) $row->body)];
                if (strtotime((string) $row->fetched_at) < now()->subDays((int) config('commerce.pictures.refresh_days', 30))->getTimestamp()) {
                    $this->ask($id);
                }
            } elseif ($current && $row->retry_at !== null && strtotime((string) $row->retry_at) > now()->getTimestamp()) {
                $out[$id] = ['state' => 'none', 'src' => null];
            } else {
                $this->ask($id);
                $out[$id] = ['state' => 'pending', 'src' => null];
            }
        }

        return $out;
    }

    /** Fetches a product's picture and keeps a small one (FetchProductPicture, on the queue). */
    public function fetch(string $productId): void
    {
        $source = $this->sources([$productId])[$productId] ?? null;
        if ($source === null) {
            return;
        }
        $picture = null;
        $reason = null;
        try {
            $picture = PictureThumbnail::of($source['media'] !== null ? $this->fromFiles($source['media']) : $this->fromStore((string) $source['url']));
        } catch (ResponseTooLarge) {
            $reason = 'too-large';
        } catch (UnsafeUrl) {
            $reason = 'unsafe-address';
        } catch (UnreadablePicture $e) {
            $reason = $e->reason;
        } catch (ConnectionException) {
            $reason = 'not-reached'; // the site's fault: nothing to report
        }
        // a picture that was there stays when a refresh of the same one fails
        DB::statement(<<<'SQL'
            insert into commerce_product_pictures (product_id, workspace_id, source_key, status, mime, body, reason, retry_at, fetched_at)
            select p.id, p.workspace_id, ?, ?, ?, decode(?, 'base64'), ?, ?, now() from commerce_products p where p.id = ?
            on conflict (product_id) do update set
                source_key = excluded.source_key, status = excluded.status, mime = excluded.mime, body = excluded.body,
                reason = excluded.reason, retry_at = excluded.retry_at, fetched_at = excluded.fetched_at
            where excluded.status = 'ready' or commerce_product_pictures.status = 'failed' or commerce_product_pictures.source_key <> excluded.source_key
            SQL, [
            self::key($source), $picture === null ? 'failed' : 'ready', $picture['mime'] ?? null, $picture === null ? null : base64_encode($picture['bytes']), $reason,
            $picture === null ? now()->addHours((int) config('commerce.pictures.retry_hours', 6)) : null, $productId,
        ]);
    }

    /**
     * Where each product's picture is kept; products without one, or of a System Lab workspace (nothing there calls
     * outside), are left out.
     *
     * @param  list<string>  $ids
     * @return array<string, array{url: string|null, media: string|null}>
     */
    private function sources(array $ids): array
    {
        $out = [];
        $rows = DB::table('commerce_products as p')->join('workspaces as w', 'w.id', '=', 'p.workspace_id')
            ->whereIn('p.id', $ids)->where('p.status', '<>', 'deleted')->get(['p.id', 'p.source', 'p.image_url', 'p.media_id', 'w.sandbox']);
        foreach ($rows as $r) {
            if ($r->media_id !== null) {
                $out[(string) $r->id] = ['url' => null, 'media' => (string) $r->media_id];
            } elseif ($r->source === 'store' && is_string($r->image_url) && $r->image_url !== '' && ! (bool) $r->sandbox) {
                $out[(string) $r->id] = ['url' => $r->image_url, 'media' => null];
            }
        }

        return $out;
    }

    private function ask(string $productId): void
    {
        $workspace = $this->tenant->require();
        // one workspace's catalogue can't fill the queue
        RateLimiter::attempt('product-pictures:'.$workspace, (int) config('commerce.pictures.per_minute', 120), function () use ($productId): void {
            FetchProductPicture::dispatch($productId);
        });
    }

    /** @throws UnsafeUrl|ResponseTooLarge|UnreadablePicture */
    private function fromStore(string $url): string
    {
        $timeout = (int) config('commerce.pictures.timeout', 10);
        $http = Http::withHeaders(['Accept' => 'image/webp,image/jpeg,image/png,image/gif', 'User-Agent' => 'Trik/1.0 (+https://trik.chat)'])
            ->timeout($timeout)->connectTimeout(min(5, $timeout));
        $answer = (new ResponseLimit((int) config('commerce.pictures.max_bytes', 10485760)))
            ->send($http, fn (PendingRequest $h): Response => $this->safe->send($h, 'GET', self::smaller($url), maxRedirects: 2));
        if (! $answer->successful()) {
            throw new UnreadablePicture('http-'.$answer->status());
        }

        return $answer->body();
    }

    private function fromFiles(string $mediaId): string
    {
        $file = $this->media->find($mediaId);
        if ($file === null || $file->status !== MediaStatus::Clean) {
            throw new UnreadablePicture('file-not-clean'); // still being scanned, or refused by the scan
        }
        $max = (int) config('commerce.pictures.max_bytes', 10485760);
        $bytes = (string) stream_get_contents($this->media->readStream($mediaId), $max + 1);

        return strlen($bytes) > $max ? throw new UnreadablePicture('too-large') : $bytes;
    }

    /** Shopify's own CDN makes the picture smaller when asked (`width`): a 6,000 pixel photo isn't fetched for a thumbnail. */
    private static function smaller(string $url): string
    {
        return parse_url($url, PHP_URL_HOST) === 'cdn.shopify.com' && ! str_contains((string) parse_url($url, PHP_URL_QUERY), 'width=')
            ? $url.(str_contains($url, '?') ? '&' : '?').'width='.PictureThumbnail::SIDE * 2 : $url;
    }

    /** @param array{url: string|null, media: string|null} $source */
    private static function key(array $source): string
    {
        return hash('sha256', $source['media'] !== null ? 'media:'.$source['media'] : 'url:'.$source['url']);
    }
}
