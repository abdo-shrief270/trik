<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ConfirmationEngine;

/**
 * A confirmation message failed (#194, #198): a person calls instead. Not unique: a batch's worker that is killed before its commit
 * would leave the lock, and the batch done again would find it and queue nothing (BatchJobs). A message fails once, and the run is looked at again.
 */
final class HandleFailedSend implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $runId, public readonly string $messageId) {}

    public function handle(ConfirmationEngine $engine): void
    {
        $engine->sendFailed($this->runId, $this->messageId);
    }
}
