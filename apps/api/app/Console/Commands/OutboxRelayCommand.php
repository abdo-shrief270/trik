<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Events\Outbox\OutboxRelay;
use App\Support\Events\Outbox\OutboxTransport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Publishes the outbox (#29): `trik:outbox:relay` runs every minute from the scheduler (one pass, then as many full
 * batches as come back within --seconds). Logs one `outbox.relay` line per run with what it did and the backlog (the
 * metrics: published, failed, pending, oldest age), and only when something happened or something waits.
 */
final class OutboxRelayCommand extends Command
{
    protected $signature = 'trik:outbox:relay
        {--limit= : Rows per pass and shard (default trik.outbox.batch)}
        {--seconds=50 : Keep relaying full batches for up to this long}';

    protected $description = 'Publish unpublished outbox events (transport: trik.outbox.transport)';

    public function handle(OutboxRelay $relay, OutboxTransport $transport): int
    {
        $limit = max(1, min(5000, (int) ($this->option('limit') ?? config('trik.outbox.batch', 500))));
        $until = microtime(true) + max(0, (int) $this->option('seconds'));
        $totals = ['published' => 0, 'failed' => 0];

        do {
            $pass = $relay->relayOnce($limit);
            $totals['published'] += $pass['published'];
            $totals['failed'] += $pass['failed'];
        } while ($pass['failed'] === 0 && $pass['published'] >= $limit && microtime(true) < $until);

        $backlog = $relay->backlog();
        $pending = array_sum(array_column($backlog, 'pending'));
        $oldest = max([0, ...array_map(fn (array $b): int => (int) $b['oldest_seconds'], $backlog)]);

        if ($totals['published'] + $totals['failed'] + $pending > 0) {
            Log::info('outbox.relay', [...$totals, 'pending' => $pending, 'oldest_seconds' => $oldest, 'transport' => $transport->name()]);
        }
        $this->line(sprintf('published %d, failed %d, pending %d (oldest %ds) via %s', $totals['published'], $totals['failed'], $pending, $oldest, $transport->name()));

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
