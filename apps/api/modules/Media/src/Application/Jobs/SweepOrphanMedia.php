<?php

declare(strict_types=1);

namespace Modules\Media\Application\Jobs;

use App\Support\Queue\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Media\Application\MediaLibrary;

/**
 * Deletes a workspace's stored bytes that no file row stands for (queued daily by media:prune inside the workspace,
 * once per workspace at a time).
 */
final class SweepOrphanMedia implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $workspaceId, public readonly string $disk)
    {
        $this->onQueue(LongQueue::name((string) config('media.queue', 'default')));
    }

    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->disk;
    }

    public function handle(MediaLibrary $library): void
    {
        $library->sweepOrphans($this->disk);
    }
}
