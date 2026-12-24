<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\Features\RollbackGuard;

/** Run before rolling back to a release without feature flags v2 (docs/releases/v1.8.0.md, "Rolling back"). */
final class FeaturesRollbackGuardCommand extends Command
{
    protected $signature = 'platform:features-rollback-guard {--apply : Store the overrides (without it, only shows them)} {--clear : Remove what an earlier run stored}';

    protected $description = 'Keep features that a rule turns off, and invented ad spend, off while a release without feature flags v2 serves';

    public function handle(RollbackGuard $guard): int
    {
        if ($this->option('clear')) {
            $this->info("Removed {$guard->clear()} guard overrides.");

            return self::SUCCESS;
        }
        $apply = (bool) $this->option('apply');
        $result = $guard->run($apply);
        foreach ($result['features'] as $feature => $workspaces) {
            $this->line("{$feature}: {$workspaces} workspaces");
        }
        $this->info(array_sum($result['features']).($apply ? ' overrides stored.' : ' overrides needed; run again with --apply to store them.'));
        if ($result['invented'] > 0) {
            $this->warn("ad_spend is on for {$result['invented']} of these: the previous release would show them invented ad spend (PROFIT_AD_SPEND_DRIVER is not `live`), so it is turned off too.");
        }
        if ($result['ending'] > 0) {
            $this->warn("{$result['ending']} overrides on have an end date, which the previous release ignores: end them by hand when it comes.");
        }

        return self::SUCCESS;
    }
}
