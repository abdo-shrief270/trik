<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use App\Support\Database\MonthlyPartitions;
use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Modules\Platform\Infrastructure\AuditLockdown;

/** Audit log partitions ahead (locked down: insert and read only), and dropped after the retention (24 months). */
final class MaintainCommand extends Command
{
    protected $signature = 'platform:maintain';

    protected $description = 'Create platform audit partitions ahead, lock them down, drop expired ones';

    public function handle(Shards $shards): int
    {
        $connection = $shards->catalogOwner(); // the HQ audit log lives in the catalog (ADR 0015)

        foreach (MonthlyPartitions::ensure('platform_audit_events', now(), 3, $connection) as $created) {
            $this->info("created {$created}");
        }
        AuditLockdown::apply($connection);

        $months = max(12, (int) config('trik.platform.audit_retention_months', 24));
        foreach (MonthlyPartitions::dropOlderThan('platform_audit_events', now()->subMonths($months), $connection) as $dropped) {
            $this->info("dropped {$dropped}");
        }

        return self::SUCCESS;
    }
}
