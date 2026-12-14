<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\WakeSnoozed;

/** Every minute: brings snoozed conversations back when their time comes (#67), on every shard. */
final class WakeSnoozedCommand extends Command
{
    protected $signature = 'inbox:wake-snoozed {--limit=5000}';

    protected $description = 'Bring snoozed conversations back when their time comes';

    public function handle(Shards $shards, WakeSnoozed $wake): int
    {
        $woken = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach ($wake->due(DB::connection($connection), (int) $this->option('limit')) as $workspaceId => $ids) {
                $woken += $wake->wake($workspaceId, $ids);
            }
        }

        $this->info("Woke {$woken} conversation(s).");

        return self::SUCCESS;
    }
}
