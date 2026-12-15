<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ConfirmationEngine;

/** A confirmation message failed (#194, #198): a person calls instead. Unique per message. */
final class HandleFailedSend implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $runId, public readonly string $messageId) {}

    public function uniqueId(): string
    {
        return 'confirmation-failed:'.$this->messageId;
    }

    public function handle(ConfirmationEngine $engine): void
    {
        $engine->sendFailed($this->runId, $this->messageId);
    }
}
