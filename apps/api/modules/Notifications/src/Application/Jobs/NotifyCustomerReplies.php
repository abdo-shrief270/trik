<?php

declare(strict_types=1);

namespace Modules\Notifications\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Notifications\Application\CustomerReplies;

/** A webhook batch's customer replies (W64), off the webhook path: queued inside the workspace (QueueTenancy), ids only. */
final class NotifyCustomerReplies implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /** @param array<string, string> $assignees conversation id => the teammate it belongs to */
    public function __construct(public readonly array $assignees) {}

    public function handle(CustomerReplies $replies): void
    {
        $replies->notify($this->assignees);
    }
}
