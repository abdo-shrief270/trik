<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\Duplicates;
use Modules\Contacts\Application\Jobs\ScanDuplicates;

/**
 * Looks for duplicate customers (#273) in every workspace with the `crm` feature whose customers changed since its last
 * scan. Nightly and off-peak; the scans start `--every` seconds apart, one at a time per workspace, so they never stand in
 * the queue in front of messages.
 */
final class ScanDuplicatesCommand extends Command
{
    protected $signature = 'contacts:scan-duplicates {--limit=5000 : Workspaces a shard} {--every=3 : Seconds between two scans}';

    protected $description = 'Queue the nightly search for duplicate customers';

    public function handle(Shards $shards, TenantContext $tenant, Duplicates $duplicates): int
    {
        $every = max(0, (int) $this->option('every'));
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            $here = 0;
            foreach ($duplicates->due(DB::connection($connection)) as $ws) {
                if ($here >= $limit) {
                    break; // the rest waited least: tomorrow
                }
                if (! Features::enabled('crm', $ws)) {
                    continue; // they never take the place of one that has it
                }
                $here++;
                $tenant->run($ws, function () use ($ws, $queued, $every): void {
                    ScanDuplicates::dispatch($ws)->delay(now()->addSeconds($queued * $every));
                });
                $queued++;
            }
        }
        $this->info("Queued {$queued} duplicate scan(s).");

        return self::SUCCESS;
    }
}
