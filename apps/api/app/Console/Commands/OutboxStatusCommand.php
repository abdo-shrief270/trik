<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Events\Outbox\OutboxRelay;
use App\Support\Events\Outbox\OutboxTransport;
use Illuminate\Console\Command;

/** The outbox backlog per shard (#29): unpublished rows, the oldest one's age and the most attempts (a stuck relay). */
final class OutboxStatusCommand extends Command
{
    protected $signature = 'trik:outbox:status {--json : Print JSON}';

    protected $description = 'Show the outbox backlog per shard';

    public function handle(OutboxRelay $relay, OutboxTransport $transport): int
    {
        $backlog = $relay->backlog();

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(['transport' => $transport->name(), 'shards' => $backlog], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line('Transport: '.$transport->name());
        $this->table(['Shard', 'Pending', 'Oldest (s)', 'Max attempts'], array_map(
            fn (int $shard, array $b): array => [$shard, $b['pending'], $b['oldest_seconds'] ?? '-', $b['max_attempts']],
            array_keys($backlog), array_values($backlog),
        ));

        return self::SUCCESS;
    }
}
