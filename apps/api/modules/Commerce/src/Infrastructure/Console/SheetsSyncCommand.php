<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Jobs\SyncGoogleSheet;

/**
 * Every minute (owner connection, ids only, each shard): queues a sync for the Google Sheets stores that are set up and
 * due (last synced over `commerce.sheets.sync_minutes` ago), inside their workspace. A store's syncs never overlap
 * (unique job).
 */
final class SheetsSyncCommand extends Command
{
    protected $signature = 'commerce:sheets-sync';

    protected $description = 'Queue the Google Sheets syncs that are due';

    public function handle(TenantContext $context, Shards $shards): int
    {
        $queued = 0;
        $due = now()->subMinutes(max(1, (int) config('commerce.sheets.sync_minutes', 5)))->addSeconds(20);
        foreach ($shards->shardOwners() as $connection) {
            $stores = DB::connection($connection)->table('commerce_stores')
                ->where('platform', 'sheets')->where('status', 'active')
                ->whereRaw("config->>'spreadsheet_id' is not null")
                ->where(fn ($q) => $q->whereNull('last_sync_at')->orWhere('last_sync_at', '<', $due))
                // after an error, wait as long as after a success (a refused sheet isn't asked again every minute)
                ->where(fn ($q) => $q->whereNull('last_error_at')->orWhere('last_error_at', '<', $due))
                ->orderBy('last_sync_at')->limit(2000)
                ->get(['id', 'workspace_id']);

            foreach ($stores as $s) {
                $workspaceId = (string) $s->workspace_id;
                if (! Features::enabled('commerce', $workspaceId) || ! Features::enabled('commerce_sheets', $workspaceId)) {
                    continue;
                }
                $context->run($workspaceId, function () use ($workspaceId, $s): void {
                    SyncGoogleSheet::dispatch($workspaceId, (string) $s->id);
                });
                $queued++;
            }
        }
        $this->info("Queued {$queued} sheet sync(s).");

        return self::SUCCESS;
    }
}
