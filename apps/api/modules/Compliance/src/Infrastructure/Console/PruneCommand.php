<?php

declare(strict_types=1);

namespace Modules\Compliance\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily (owner connection, across workspaces): drops data exports past their expiry (the request rows stay, as the
 * record), and reports direct requests past their deadline (#293, the SLA): counts only, never who.
 */
final class PruneCommand extends Command
{
    protected $signature = 'compliance:prune';

    protected $description = 'Drop expired privacy data exports';

    public function handle(Shards $shards): int
    {
        $dropped = $overdue = 0;
        foreach ($shards->shardOwners() as $connection) { // each shard's database (ADR 0015)
            $dropped += DB::connection($connection)->table('compliance_requests')
                ->whereNotNull('export')
                ->where('export_expires_at', '<', now())
                ->update(['export' => null]);
            $overdue += DB::connection($connection)->table('compliance_requests')
                ->where('status', '<>', 'done')->where('due_at', '<', now())->count();
        }

        $this->info("Dropped {$dropped} expired export(s).");
        if ($overdue > 0) {
            $this->warn("{$overdue} privacy request(s) past their deadline.");
            Log::warning('compliance.requests_overdue', ['count' => $overdue]);
        }

        return self::SUCCESS;
    }
}
