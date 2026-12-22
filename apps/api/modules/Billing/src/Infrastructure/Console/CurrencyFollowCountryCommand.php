<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Modules\Billing\Application\CountryRuleBackfill;

/**
 * Moves unpaid, unlocked subscriptions to the country rule on every shard (CountryRuleBackfill, owner decision
 * 2026-12-21). The migration 2026_12_31_000610 runs it on each database it migrates; this re-runs it (safe to repeat).
 */
final class CurrencyFollowCountryCommand extends Command
{
    protected $signature = 'billing:currency-follow-country {--batch=500}';

    protected $description = 'Move unpaid, unlocked subscriptions to the billing currency of their country (audited)';

    public function handle(Shards $shards, CountryRuleBackfill $backfill): int
    {
        $moved = 0;
        $failed = 0;
        foreach ($shards->shardOwners() as $connection) {
            $result = $backfill->run($connection, max(1, (int) $this->option('batch')));
            $moved += $result['moved'];
            $failed += $result['failed'];
        }
        $this->info("Billing currency: {$moved} subscription(s) moved to the country rule, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
