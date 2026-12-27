<?php

declare(strict_types=1);

namespace Modules\Contacts\Application\Jobs;

use App\Support\Queue\LongQueue;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Contacts\Application\Duplicates;

/** Finds the workspace's suspected duplicate customers (#273), queued inside the workspace (QueueTenancy); one at a time. */
final class ScanDuplicates implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue(LongQueue::name());
    }

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(Duplicates $duplicates, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, fn (): int => $duplicates->scan());
    }
}
