<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ChangeFlow;

/** Tells the customer their change was applied (#111), on the queue after the approval commits. */
final class NotifyChangeApproved implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $orderId, public readonly ?string $actorId) {}

    public function handle(ChangeFlow $flow): void
    {
        $flow->approved($this->orderId, $this->actorId);
    }
}
