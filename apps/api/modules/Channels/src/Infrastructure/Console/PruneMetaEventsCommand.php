<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily: Meta deliveries processed more than 30 days ago, and Facebook logins that expired more than a day ago (their
 * encrypted user tokens with them), on each shard (the owner connection, in batches; pending deliveries are kept).
 */
final class PruneMetaEventsCommand extends Command
{
    public const int KEEP_DAYS = 30;

    protected $signature = 'channels:prune-meta-events';

    protected $description = 'Delete processed Meta deliveries older than 30 days and expired Facebook logins';

    public function handle(Shards $shards): int
    {
        $deleted = 0;
        foreach ($shards->shardOwners() as $connection) {
            $db = DB::connection($connection);
            do {
                $n = $db->delete("delete from channels_meta_events where id in (select id from channels_meta_events where status <> 'pending' and created_at < ? limit 5000)", [now()->subDays(self::KEEP_DAYS)]);
                $deleted += $n;
            } while ($n === 5000);
            $db->delete('delete from channels_connect_sessions where expires_at < ?', [now()->subDay()]);
        }
        $this->info("Deleted {$deleted} Meta deliveries.");

        return self::SUCCESS;
    }
}
