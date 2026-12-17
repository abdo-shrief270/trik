<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/** running → (waiting → running)* → completed | exited | failed. */
enum RunStatus: string
{
    case Running = 'running';
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Exited = 'exited';       // a journey's exit (the customer ordered), a stop step, a handoff, the automation archived
    case Failed = 'failed';

    public function isLive(): bool
    {
        return $this === self::Running || $this === self::Waiting;
    }
}
