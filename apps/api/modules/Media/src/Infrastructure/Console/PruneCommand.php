<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Console;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Application\Jobs\PruneMedia;
use Modules\Media\Application\Jobs\SweepOrphanMedia;

/**
 * Daily: files whose retention ended (message media after MEDIA_RETENTION_DAYS, uploads never sent after a day,
 * quarantined files after MEDIA_QUARANTINE_DAYS). Reads each shard on the owner connection (ids only, the partial index
 * on expires_at), then queues the deletes inside each workspace, 200 files a job.
 *
 * Then the orphan sweep: one SweepOrphanMedia per workspace folder on the media disk (`<workspace>/…`), for workspaces
 * that still exist, inside each workspace (bytes left by a rolled-back store, see MediaLibrary::sweepOrphans).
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

        $swept = 0;
        $disk = (string) config('media.disk', 'media');
        foreach (array_chunk(self::workspaceFolders($disk), 500) as $folders) {
            foreach (Catalog::table('workspaces')->whereIn('id', $folders)->pluck('id') as $workspaceId) {
                $tenant->run((string) $workspaceId, function () use ($workspaceId, $disk): void {
                    SweepOrphanMedia::dispatch((string) $workspaceId, $disk);
                });
                $swept++;
            }
        }
        $this->info("Queued the orphan sweep for {$swept} workspace(s).");

        return self::SUCCESS;
    }

    /**
     * The workspace folders at the top of a media disk (`quarantine/` and anything not named by a workspace id left out).
     *
     * @return list<string>
     */
    public static function workspaceFolders(string $disk): array
    {
        return array_values(array_filter(Storage::disk($disk)->directories(''), fn (string $dir): bool => Str::isUuid($dir)));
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
