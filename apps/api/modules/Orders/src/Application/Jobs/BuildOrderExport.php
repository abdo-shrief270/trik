<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Orders\Application\OrderExports;

/** Builds an orders export (W5) in its workspace (QueueTenancy), then emails the requester a link. */
final class BuildOrderExport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly string $exportId) {}

    public function handle(OrderExports $exports): void
    {
        $exports->build($this->exportId);
    }
}
