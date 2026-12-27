<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Jobs;

use App\Support\Queue\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Orders\Application\OrderExports;
use Throwable;

/** Builds an orders export (W5) in its workspace (QueueTenancy), then emails the requester a link. */
final class BuildOrderExport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly string $exportId)
    {
        $this->onQueue(LongQueue::name());
    }

    public function handle(OrderExports $exports): void
    {
        $exports->build($this->exportId);
    }

    /** Killed or past its time: the row must not say "running" for ever, nor a half-written file stay. */
    public function failed(?Throwable $e): void
    {
        app(OrderExports::class)->failed($this->exportId, $e?->getMessage() ?? 'The job failed.');
    }
}
