<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\TaskReminders;

/** Every minute: queues the due task reminders (#272), one job per workspace, on every shard. */
final class ContactsTickCommand extends Command
{
    protected $signature = 'contacts:tick {--limit=5000}';

    protected $description = 'Queue due task reminders';

    public function handle(Shards $shards, TaskReminders $reminders): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach ($reminders->due(DB::connection($connection), (int) $this->option('limit')) as $workspaceId => $ids) {
                if (! Features::enabled('crm', $workspaceId)) {
                    continue; // the feature turned off: the reminders wait
                }
                $reminders->queue($workspaceId, $ids);
                $queued += count($ids);
            }
        }
        $this->info("Queued {$queued} task reminder(s).");

        return self::SUCCESS;
    }
}
