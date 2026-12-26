<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Modules\Commerce\Application\Catalog\ProductPictures;

/**
 * The products' pictures somebody looked for (#112), fetched and made small inside their workspace (QueueTenancy).
 *
 * It shares its queue, and production's few workers, with customers' messages, and a shop's site may be slow, dead or meant
 * to hold us up. So one job at a time fetches pictures in the whole system, and for a short while: what it doesn't reach is
 * asked for again by whoever still looks at it. The others wait on the queue, not in a worker, and give up after a minute.
 */
final class FetchProductPictures implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** No new picture is started after this; the last one may take three times `commerce.pictures.timeout`. */
    private const int SECONDS = 15;

    private const int WAIT_SECONDS = 60;

    public int $tries = 40; // each wait for its turn is one; a picture itself is never tried twice (ProductPictures::fetch)

    public int $maxExceptions = 1;

    public int $timeout = 50;

    public readonly int $askedAt;

    /** @param list<string> $productIds */
    public function __construct(public readonly array $productIds)
    {
        $this->askedAt = now()->getTimestamp();
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function handle(ProductPictures $pictures): void
    {
        $turn = Cache::lock('product-pictures:turn', $this->timeout + 10);
        if (! $turn->get()) {
            if (now()->getTimestamp() - $this->askedAt < self::WAIT_SECONDS) {
                $this->release(random_int(2, 5));
            } else {
                $pictures->forgotten($this->productIds);
            }

            return;
        }
        try {
            $until = microtime(true) + self::SECONDS;
            foreach ($this->productIds as $id) {
                if (microtime(true) < $until) {
                    $pictures->fetch($id);
                }
            }
        } finally {
            $pictures->forgotten($this->productIds);
            $turn->release();
        }
    }
}
