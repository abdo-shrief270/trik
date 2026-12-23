<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Jobs;

use App\Support\Queue\UniqueWhenQueued;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Profit\Application\Recompute;

/**
 * A cost, rate or settings change (#220, #221): finds the workspace's days from `$from` on that have orders, computed
 * profit or ad spend (bounded by `profit.recompute_days`) and queues each day's RecomputeProfitDay. Runs in the queue so
 * the request that saved the change never scans the orders; unique while queued per workspace and start day.
 * The unique lock is taken only when a queue really holds the job (UniqueWhenQueued: not on `sync` or `null`), and
 * held for the job's delay plus `$uniqueFor` (LockOutlastsDelay).
 */
final class RecomputeProfitSince implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

    /**
     * Seconds the days' jobs are spread over (`profit:backfill`: a workspace's 400 days never land on the queue at the
     * same second). Not readonly, with a default: a job queued by the previous release unserializes with 0.
     */
    public int $spread = 0;

    public function __construct(public readonly string $workspaceId, public readonly string $from, int $spread = 0)
    {
        $this->spread = max(0, $spread);
    }

    public function uniqueId(): string
    {
        return $this->workspaceId.'|'.$this->from;
    }

    public function handle(Recompute $recompute, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, function () use ($recompute): void {
            $recompute->days($this->workspaceId, $recompute->daysSince($this->workspaceId, $this->from), 0, $this->spread);
        });
    }
}
