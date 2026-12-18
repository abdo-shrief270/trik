<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Ai\Application\KnowledgeIndexer;

/** Indexes one knowledge source, inside its workspace (QueueTenancy carries it). */
final class IngestSource implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(public readonly string $sourceId)
    {
        $this->onQueue((string) config('ai.queue', 'default'));
    }

    public function handle(KnowledgeIndexer $indexer): void
    {
        $indexer->index($this->sourceId);
    }
}
