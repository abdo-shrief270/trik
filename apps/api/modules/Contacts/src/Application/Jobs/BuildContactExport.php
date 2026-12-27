<?php

declare(strict_types=1);

namespace Modules\Contacts\Application\Jobs;

use App\Support\Queue\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Contacts\Application\ContactExports;
use Throwable;

/** Builds a contact export (#78) in its workspace (QueueTenancy), then emails the requester a link. */
final class BuildContactExport implements ShouldQueue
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

    public function handle(ContactExports $exports): void
    {
        $exports->build($this->exportId);
    }

    /** Killed or past its time: the row must not say "running" for ever, nor a half-written file stay. */
    public function failed(?Throwable $e): void
    {
        app(ContactExports::class)->failed($this->exportId, $e?->getMessage() ?? 'The job failed.');
    }
}
