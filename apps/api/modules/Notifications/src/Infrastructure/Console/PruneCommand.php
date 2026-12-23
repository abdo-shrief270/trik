<?php

declare(strict_types=1);

namespace Modules\Notifications\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Application\NotificationFeed;

/** Daily: notifications older than `notifications.keep_days` (30) are deleted, on every shard (owner connection). */
final class PruneCommand extends Command
{
    protected $signature = 'notifications:prune';

    protected $description = 'Delete notifications older than the keep period (30 days)';

    public function handle(Shards $shards): int
    {
        $deleted = 0;
        foreach ($shards->shardOwners() as $connection) {
            $deleted += NotificationFeed::prune(DB::connection($connection), (int) config('trik.notifications.keep_days', 30));
        }
        $this->info("Deleted {$deleted} notification(s).");

        return self::SUCCESS;
    }
}
