<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Jobs;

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
 */
final class RecomputeProfitSince implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $uniqueFor = 900;

    public function __construct(public readonly string $workspaceId, public readonly string $from) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.'|'.$this->from;
    }

    public function handle(Recompute $recompute, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, function () use ($recompute): void {
            $recompute->days($this->workspaceId, $recompute->daysSince($this->workspaceId, $this->from));
        });
    }
}
