<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Commerce\Application\Catalog\ProductPictures;

/** A product's picture somebody looked for (#112), fetched and made small inside its workspace (QueueTenancy). One at a time each. */
final class FetchProductPicture implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1; // what fails is remembered and tried again hours later

    public int $timeout = 45;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $productId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'product-picture:'.$this->productId;
    }

    public function handle(ProductPictures $pictures): void
    {
        $pictures->fetch($this->productId);
    }
}
