<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\MessageCosts\Application\BudgetAlerts;

/**
 * Sends the budget alerts a webhook batch crossed (#136), in the workspace (QueueTenancy carries it). Unique per
 * workspace for a minute: a flood of batches over a level queues one job; BudgetAlerts re-checks under the budget's
 * lock, so a level is never sent twice.
 */
final class BudgetAlertsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(BudgetAlerts $alerts): void
    {
        $alerts->check($this->workspaceId);
    }
}
