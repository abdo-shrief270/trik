<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Events\Outbox\OutboxRelay;
use Illuminate\Console\Command;

/** Deletes published outbox rows and consumed-event marks older than the retention (#29; daily from the scheduler). */
final class OutboxPruneCommand extends Command
{
    protected $signature = 'trik:outbox:prune {--days= : Keep this many days (default trik.outbox.retention_days)}';

    protected $description = 'Delete published outbox events and consumed-event marks past their retention';

    public function handle(OutboxRelay $relay): int
    {
        $days = max(1, (int) ($this->option('days') ?? config('trik.outbox.retention_days', 7)));
        $deleted = $relay->prune($days);
        $this->line(sprintf('deleted %d published events and %d consumed marks older than %d days', $deleted['outbox'], $deleted['consumed'], $days));

        return self::SUCCESS;
    }
}
