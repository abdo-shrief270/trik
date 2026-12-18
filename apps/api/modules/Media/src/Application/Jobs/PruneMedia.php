<?php

declare(strict_types=1);

namespace Modules\Media\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Media\Application\MediaLibrary;

/** Deletes a workspace's files whose retention ended (queued by media:prune inside the workspace). */
final class PruneMedia implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @param list<string> $ids */
    public function __construct(public readonly array $ids)
    {
        $this->onQueue((string) config('media.queue', 'default'));
    }

    public function handle(MediaLibrary $library): void
    {
        $library->delete($this->ids);
    }
}
