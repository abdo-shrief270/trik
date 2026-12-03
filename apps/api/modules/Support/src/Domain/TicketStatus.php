<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

/** A ticket's life: new → open → waiting (on the seller) → solved → closed. Closed is final. */
enum TicketStatus: string
{
    case New = 'new';
    case Open = 'open';
    case Waiting = 'waiting';
    case Solved = 'solved';
    case Closed = 'closed';

    /** Still needs someone: in the queue. */
    public function active(): bool
    {
        return in_array($this, [self::New, self::Open, self::Waiting], true);
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return ['new', 'open', 'waiting'];
    }
}
