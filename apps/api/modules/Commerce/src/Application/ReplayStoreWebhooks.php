<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Jobs\ProcessStoreWebhooks;

/**
 * Gives the current workspace's parked store deliveries (gave up after MAX_ATTEMPTS, kept with their error) another
 * full set of attempts, and wakes the drain (#425). Processed deliveries are never replayed. Call inside the workspace.
 * Returns how many.
 */
final class ReplayStoreWebhooks
{
    public function handle(string $workspaceId): int
    {
        $count = DB::table('commerce_webhook_events')->where('workspace_id', $workspaceId)->whereNull('processed_at')
            ->where('attempts', '>=', ProcessStoreWebhooks::MAX_ATTEMPTS)->update(['attempts' => 0, 'last_error' => null]);
        if ($count > 0) {
            ProcessStoreWebhooks::dispatch($workspaceId);
        }

        return $count;
    }
}
