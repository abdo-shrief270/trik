<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\Jobs\RefreshNumberHealth;

/**
 * Hourly (#54): queues a health refresh for every active number (System Lab and test numbers excepted), each in its
 * workspace. Across workspaces on each shard's owner connection, ids only.
 */
final class HealthCommand extends Command
{
    protected $signature = 'whatsapp:health';

    protected $description = 'Refresh the quality, messaging tier and status of every connected WhatsApp number';

    public function handle(TenantContext $context, Shards $shards): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            DB::connection($connection)->table('whatsapp_numbers')
                ->where('status', 'active')->where('is_test', false)->where('provider', '!=', 'lab')
                ->orderBy('id')->select(['id', 'workspace_id'])
                ->chunk(500, function ($rows) use ($context, &$queued): void {
                    foreach ($rows as $row) {
                        // a statement: PendingDispatch queues on destruction, which must happen inside the workspace
                        $context->run((string) $row->workspace_id, function () use ($row): void {
                            RefreshNumberHealth::dispatch((string) $row->id);
                        });
                        $queued++;
                    }
                });
        }

        $this->info($queued.' numbers queued');

        return self::SUCCESS;
    }
}
