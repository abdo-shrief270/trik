<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Jobs;

use App\Support\Queue\UniqueWhenQueued;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Profit\Application\ProfitDays;

/**
 * One workspace day's profit and rollups (#220, #223), in its workspace (QueueTenancy, and the id it carries). Unique
 * while queued: changes during the delay join it; a change after it started queues the next run, which sees it.
 * The unique lock is taken only when a queue really holds the job (UniqueWhenQueued: not on `sync` or `null`), and
 * held for the job's delay plus `$uniqueFor` (LockOutlastsDelay).
 */
final class RecomputeProfitDay implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use LockOutlastsDelay;
    use Queueable;
    use UniqueWhenQueued;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** Seconds the lock outlasts the job's delay (LockOutlastsDelay::uniqueFor). */
    public int $uniqueFor = 900;

    public function __construct(public readonly string $workspaceId, public readonly string $day) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.'|'.$this->day;
    }

    public function handle(ProfitDays $days, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, fn () => $days->compute($this->workspaceId, $this->day));
    }
}
