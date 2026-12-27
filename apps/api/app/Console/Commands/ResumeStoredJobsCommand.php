<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Queue\BatchJobs;
use App\Support\Queue\StoredJobs;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Every minute: queues the jobs that a killed process stored and never queued (StoredJobs), on every shard, each in its workspace. */
final class ResumeStoredJobsCommand extends Command
{
    protected $signature = 'queue:resume-stored';

    protected $description = 'Queue the jobs that a killed process stored with a change and never queued';

    public function handle(Shards $shards, TenantContext $tenant, StoredJobs $jobs, BatchJobs $batch): int
    {
        if (! $batch->available()) {
            return self::SUCCESS; // no Redis queue: nothing is ever stored
        }
        [$queued, $failed] = [0, 0];
        $shards->eachOwner(function (Connection $owner) use ($tenant, $jobs, &$queued, &$failed): void {
            foreach ($owner->table('queue_stored_jobs')->whereRaw('created_at < now() - make_interval(secs => ?)', [StoredJobs::LEFT_SECONDS])->distinct()->pluck('workspace_id') as $workspace) {
                try {
                    while (($rows = $tenant->run((string) $workspace, fn (): int => $jobs->queueLeft())) > 0) {
                        $queued += $rows;
                    }
                } catch (Throwable $e) { // the other workspaces go on
                    report($e);
                    $failed++;
                }
            }
        });
        if ($queued > 0) {
            Log::warning('queue.stored_jobs_resumed', ['rows' => $queued]); // a process died between a commit and the queue
        }
        $this->info("{$queued} stored jobs queued, {$failed} workspaces failed");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
