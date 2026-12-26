<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Commerce\Application\Jobs\FetchProductPictures;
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
 *    couldn't be read isn't tried again for some hours, whatever stopped it (a killed worker too).
 *
 * Call inside the workspace.
 */
final class ProductPictures
{
    public const int MAX_IDS = 20;

    /** The `reason` of a picture somebody started on; it stays when the worker died of it. */
    private const string UNFINISHED = 'unfinished';

    private const int ASKED_SECONDS = 90;

    private const int SILENT_SITE_SECONDS = 600;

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
            ->get(['product_id', 'source_key', 'status', 'mime', 'reason', 'retry_at', 'fetched_at', DB::raw("encode(body, 'base64') as body")])->keyBy('product_id');

        $out = [];
        $ask = [];
        foreach ($ids as $id) {
            $source = $sources[$id] ?? null;
            if ($source === null) {
                $out[$id] = ['state' => 'none', 'src' => null];

                continue;
            }
            /** @var stdClass|null $row */
            $row = $kept->get($id);
            $wait = $row !== null && $row->retry_at !== null && strtotime((string) $row->retry_at) > now()->getTimestamp();
            $current = $row !== null && trim((string) $row->source_key) === self::key($source);
            if ($current && $row->status === 'ready') {
                // PostgreSQL breaks base64 into lines
                $out[$id] = ['state' => 'ready', 'src' => 'data:'.$row->mime.';base64,'.str_replace("\n", '', (string) $row->body)];
                if (! $wait && strtotime((string) $row->fetched_at) < now()->subDays((int) config('commerce.pictures.refresh_days', 30))->getTimestamp()) {
                    $ask[] = $id;
                }
            } elseif ($current && $wait) {
                $now = $row->reason === self::UNFINISHED && strtotime((string) $row->fetched_at) > now()->subMinute()->getTimestamp();
                $out[$id] = ['state' => $now ? 'pending' : 'none', 'src' => null];
            } else {
                $ask[] = $id;
                $out[$id] = ['state' => 'pending', 'src' => null];
            }
        }
        $this->ask($ask);

        return $out;
    }

    /** Fetches a product's picture and keeps a small one (FetchProductPictures, on the queue). */
    public function fetch(string $productId): void
    {
        $source = $this->sources([$productId])[$productId] ?? null;
        if ($source === null || ! $this->start($productId, self::key($source))) {
            return;
        }
        $picture = null;
        $reason = null;
        try {
            if ($source['url'] !== null && Cache::has($this->silentSite($source))) {
                throw new UnreadablePicture('not-reached');
            }
            $picture = PictureThumbnail::of($source['media'] !== null ? $this->fromFiles($source['media']) : $this->fromStore((string) $source['url']));
        } catch (ResponseTooLarge) {
            $reason = 'too-large';
        } catch (UnsafeUrl) {
            $reason = 'unsafe-address';
        } catch (UnreadablePicture $e) {
            $reason = $e->reason;
        } catch (ConnectionException) {
            $reason = 'not-reached'; // the site's fault: nothing to report
            Cache::put($this->silentSite($source), true, self::SILENT_SITE_SECONDS);
        }
        if ($picture !== null) {
            DB::update("update commerce_product_pictures set status = 'ready', mime = ?, body = decode(?, 'base64'), reason = null, retry_at = null, fetched_at = ? where product_id = ? and source_key = ?",
                [$picture['mime'], base64_encode($picture['bytes']), now(), $productId, self::key($source)]);
        } else { // the row start() left is the answer; a picture that was there stays when a refresh of the same one fails
            DB::update('update commerce_product_pictures set reason = ?, retry_at = ? where product_id = ? and source_key = ?',
                [$reason, $reason === 'not-reached' ? now()->addHour() : $this->later(), $productId, self::key($source)]);
        }
    }

    /**
     * These aren't on the queue any more: whoever still looks at them may ask again.
     *
     * @param  list<string>  $ids
     */
    public function forgotten(array $ids): void
    {
        foreach ($ids as $id) {
            Cache::forget('product-picture:asked:'.$id);
        }
    }

    /**
     * Says "couldn't be read" before the work starts, so a picture that takes the worker down with it isn't fetched again and
     * again. False when it is there already, or was tried a moment ago.
     */
    private function start(string $productId, string $key): bool
    {
        return DB::affectingStatement(<<<'SQL'
            insert into commerce_product_pictures as p (product_id, workspace_id, source_key, status, reason, retry_at, fetched_at)
            select c.id, c.workspace_id, ?, 'failed', ?, ?, ? from commerce_products c where c.id = ?
            on conflict (product_id) do update set
                status = case when p.source_key = excluded.source_key then p.status else 'failed' end,
                mime = case when p.source_key = excluded.source_key then p.mime end,
                body = case when p.source_key = excluded.source_key then p.body end,
                source_key = excluded.source_key, reason = excluded.reason, retry_at = excluded.retry_at,
                fetched_at = case when p.source_key = excluded.source_key and p.status = 'ready' then p.fetched_at else excluded.fetched_at end
            where p.source_key <> excluded.source_key or (p.status = 'failed' and (p.retry_at is null or p.retry_at <= ?))
                or (p.status = 'ready' and p.fetched_at < ? and (p.retry_at is null or p.retry_at <= ?))
            SQL, [
            $key, self::UNFINISHED, $this->later(), now(), $productId,
            now(), now()->subDays((int) config('commerce.pictures.refresh_days', 30)), now(),
        ]) === 1;
    }

    private function later(): CarbonInterface
    {
        return now()->addHours((int) config('commerce.pictures.retry_hours', 6));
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

    /** @param list<string> $ids */
    private function ask(array $ids): void
    {
        // one workspace's catalogue can't fill the queue
        $minute = 'product-pictures:'.$this->tenant->require();
        $room = $ids === [] ? 0 : RateLimiter::remaining($minute, (int) config('commerce.pictures.per_minute', 120));
        $new = [];
        foreach ($ids as $id) {
            if (count($new) < $room && Cache::add('product-picture:asked:'.$id, true, self::ASKED_SECONDS)) {
                $new[] = $id;
            }
        }
        if ($new !== []) {
            RateLimiter::increment($minute, 60, count($new));
            FetchProductPictures::dispatch($new);
        }
    }

    /**
     * A site that didn't answer isn't waited for again and again, picture by picture.
     *
     * @param  array{url: string|null, media: string|null}  $source
     */
    private function silentSite(array $source): string
    {
        return 'product-pictures:silent:'.$this->tenant->require().':'.hash('sha256', strtolower((string) parse_url((string) $source['url'], PHP_URL_HOST)));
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
