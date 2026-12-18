<?php

declare(strict_types=1);

namespace Modules\Compliance\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Modules\Compliance\Application\Jobs\PurgeRetainedData;

/**
 * Daily (#294): on each shard (owner connection, ids only), the workspaces with a retention setting; each gets one
 * bounded purge job, queued inside it. The `retention` feature is checked in the job.
 */
final class RetentionCommand extends Command
{
    protected $signature = 'compliance:retention';

    protected $description = 'Queue the retention purge of every workspace that set one';

    public function handle(Shards $shards, TenantContext $context): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach (self::due(DB::connection($connection)) as $workspaceId) {
                // a statement: PendingDispatch queues on destruction, which must happen inside the workspace
                $context->run($workspaceId, function () use ($workspaceId): void {
                    PurgeRetainedData::dispatch($workspaceId);
                });
                $queued++;
            }
        }

        $this->info("Queued {$queued} retention purge(s).");

        return self::SUCCESS;
    }

    /**
     * The workspaces of one shard with a retention period set (ids only; the owner connection).
     *
     * @return list<string>
     */
    public static function due(Connection $db): array
    {
        return array_values(array_map('strval', $db->table('compliance_retention')
            ->where(fn ($q) => $q->whereNotNull('conversations_days')->orWhereNotNull('media_days')->orWhereNotNull('logs_days'))
            ->orderBy('workspace_id')->pluck('workspace_id')->all()));
    }
}
