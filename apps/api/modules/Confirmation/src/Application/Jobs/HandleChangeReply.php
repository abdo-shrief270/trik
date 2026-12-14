<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ChangeFlow;

/** A customer's words for a change request (#111), read on the queue, never inside the webhook drain. */
final class HandleChangeReply implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $requestId, public readonly string $messageId) {}

    public function handle(ChangeFlow $flow): void
    {
        $flow->reply($this->requestId, $this->messageId);
    }
}
