<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\Features\FeatureTick;

/** Feature flags v2: audit entries of releases whose time came, expired overrides, "tell me" notices. Every minute. */
final class FeaturesTickCommand extends Command
{
    protected $signature = 'platform:features-tick';

    protected $description = 'Record feature releases that happened, remove expired overrides and send feature notices';

    public function handle(FeatureTick $tick): int
    {
        $done = $tick->run();
        $this->info("Releases recorded: {$done['releases']}, overrides expired: {$done['expired']}, notices: {$done['notices']}.");

        return self::SUCCESS;
    }
}
