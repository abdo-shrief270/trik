<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\WorkspaceDeletions;

/** Deletes the workspaces whose approved deletion's 24 hours are up (#427). Scheduled every five minutes. */
final class RunDeletionsCommand extends Command
{
    protected $signature = 'platform:run-deletions';

    protected $description = 'Delete workspaces whose approved deletion is due';

    public function handle(WorkspaceDeletions $deletions): int
    {
        $done = $deletions->runDue();
        $this->info("Deleted {$done} workspace(s).");

        return self::SUCCESS;
    }
}
