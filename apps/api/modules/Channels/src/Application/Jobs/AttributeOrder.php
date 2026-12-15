<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Channels\Application\Attribution;

/** A new order, attributed to its last touch (#129), on the queue (in its workspace). */
final class AttributeOrder implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $orderId) {}

    public function handle(Attribution $attribution): void
    {
        $attribution->attribute($this->orderId);
    }
}
