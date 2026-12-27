<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\Features\FeatureTick;
use Modules\Platform\Application\Turning;

/**
 * Feature flags v2: audit entries of releases whose time came, expired overrides, "tell me" notices; and the open screens are told
 * when an announcement or a release begins in the coming minute (Turning). Every minute.
 */
final class FeaturesTickCommand extends Command
{
    protected $signature = 'platform:features-tick';

    protected $description = 'Record feature releases that happened, remove expired overrides and send feature notices';

    public function handle(FeatureTick $tick, Turning $turning): int
    {
        $turning->plan(); // first: the rest may take a while
        $done = $tick->run();
        $this->info("Releases recorded: {$done['releases']}, overrides expired: {$done['expired']}, notices: {$done['notices']}.");

        return self::SUCCESS;
    }
}
