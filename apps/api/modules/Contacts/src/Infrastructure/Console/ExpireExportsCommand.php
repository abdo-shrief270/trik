<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactExports;
use Throwable;

/**
 * Hourly, on every shard: deletes the files of contact exports (#78) past their time, and closes the ones never
 * finished; and the files of deleted workspaces. Workspace ids are read on the owner connection; the work runs inside each workspace. One workspace failing doesn't stop the others.
 */
final class ExpireExportsCommand extends Command
{
    protected $signature = 'contacts:expire-exports';

    protected $description = 'Delete contact export files past their expiry';

    public function handle(TenantContext $tenant, Shards $shards, ContactExports $exports): int
    {
        $n = 0;
        $failed = 0;
        foreach ($shards->shardOwners() as $connection) {
            $ids = DB::connection($connection)->select(
                "select distinct workspace_id from contacts_exports where (status = 'ready' and expires_at <= ?) or (status in ('queued', 'running') and created_at < ?) limit 1000",
                [now(), now()->subDay()],
            );
            foreach ($ids as $row) {
                try {
                    $n += (int) $tenant->run((string) $row->workspace_id, fn (): int => $exports->expire());
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        }
        try {
            $n += ContactExports::sweep();
        } catch (Throwable $e) {
            report($e);
            $failed++;
        }
        $this->info("Contact exports: {$n} expired, {$failed} failure(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
