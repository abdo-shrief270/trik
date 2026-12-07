<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\BadgeCounts;

/** Safety net for the trigger-maintained badge counters: rebuilds them, one workspace at a time. */
final class RecountBadgesCommand extends Command
{
    protected $signature = 'inbox:recount-badges {--workspace= : only this workspace}';

    protected $description = 'Rebuild the inbox badge counters from the conversations';

    public function handle(Shards $shards): int
    {
        if ($this->option('workspace') !== null) {
            BadgeCounts::recount((string) $this->option('workspace'));
            $this->info('Recounted 1 workspace(s).');

            return self::SUCCESS;
        }

        $count = 0;
        foreach ($shards->shardOwners() as $connection) { // each shard's database (ADR 0015)
            $owner = DB::connection($connection);
            $ids = $owner->table('inbox_conversations')->distinct()->pluck('workspace_id')
                ->merge($owner->table('inbox_badge_counts')->distinct()->pluck('workspace_id'))
                ->unique()->map(fn (mixed $id): string => (string) $id)->values()->all();
            foreach ($ids as $id) {
                BadgeCounts::recount($id, $connection);
            }
            $count += count($ids);
        }

        $this->info("Recounted {$count} workspace(s).");

        return self::SUCCESS;
    }
}
