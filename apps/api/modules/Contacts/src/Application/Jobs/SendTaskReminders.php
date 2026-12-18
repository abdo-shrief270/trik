<?php

declare(strict_types=1);

namespace Modules\Contacts\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Contacts\Application\TaskReminders;

/** Sends the due task reminders of one workspace (#272), queued by `contacts:tick` inside the workspace (QueueTenancy). */
final class SendTaskReminders implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @param list<string> $taskIds */
    public function __construct(public readonly array $taskIds) {}

    public function handle(TaskReminders $reminders): void
    {
        $reminders->send($this->taskIds);
    }
}
