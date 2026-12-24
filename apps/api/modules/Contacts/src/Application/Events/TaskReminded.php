<?php

declare(strict_types=1);

namespace Modules\Contacts\Application\Events;

/** A task's reminder time came (#272; once a task, after commit): the Notifications module tells its owner. */
final readonly class TaskReminded
{
    public function __construct(public string $workspaceId, public string $taskId, public string $ownerId) {}
}
