<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Modules\Media\Application\Jobs\PruneMedia;

/**
 * Daily: files whose retention ended (message media after MEDIA_RETENTION_DAYS, uploads never sent after a day,
 * quarantined files after MEDIA_QUARANTINE_DAYS). Reads each shard on the owner connection (ids only, the partial index
 * on expires_at), then queues the deletes inside each workspace, 200 files a job.
 */
final class PruneCommand extends Command
{
    protected $signature = 'media:prune {--limit=20000}';

    protected $description = 'Delete media files whose retention ended';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            $byWorkspace = self::due(DB::connection($connection), (int) $this->option('limit'));
            foreach ($byWorkspace as $workspaceId => $ids) {
                foreach (array_chunk($ids, 200) as $chunk) {
                    $tenant->run($workspaceId, function () use ($chunk): void {
                        PruneMedia::dispatch($chunk);
                    });
                }
                $queued += count($ids);
            }
        }
        $this->info("Queued {$queued} media file(s) for deletion.");

        return self::SUCCESS;
    }

    /**
     * Files whose time is up on one shard (read as its owner: every workspace), by workspace.
     *
     * @return array<string, list<string>>
     */
    public static function due(Connection $db, int $limit): array
    {
        $byWorkspace = [];
        $rows = $db->select(
            "select id, workspace_id from media_files where status <> 'deleted' and expires_at is not null and expires_at <= now() order by expires_at limit ?",
            [$limit],
        );
        foreach ($rows as $row) {
            $byWorkspace[(string) $row->workspace_id][] = (string) $row->id;
        }

        return $byWorkspace;
    }
}
