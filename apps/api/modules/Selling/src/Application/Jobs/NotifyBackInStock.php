<?php

declare(strict_types=1);

namespace Modules\Selling\Application\Jobs;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Modules\Selling\Application\StockAlerts;
use Modules\Selling\Application\StockAlertsCarry;

/**
 * Back-in-stock alerts of one workspace (#199), capped per run (`selling.stock_alerts_per_run`). One job per workspace
 * at a time (unique by workspace); the scheduler queues it again while alerts are due. A run that stops at the cap
 * carries the workspace to the scheduler's next run (StockAlertsCarry).
 */
final class NotifyBackInStock implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(StockAlerts $alerts, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, function () use ($alerts): void {
            if (! EnsureFeatureEnabled::enabled('chat_commerce', $this->workspaceId)) {
                return;
            }
            $result = $alerts->notifyDue(max(1, (int) config('selling.stock_alerts_per_run', 200)));
            Log::info('selling.back_in_stock', $result);
            if ($result['capped']) {
                // more are due: the next five-minute run queues this workspace again (not only the next full sweep)
                StockAlertsCarry::add($this->workspaceId);
            }
        });
    }
}
