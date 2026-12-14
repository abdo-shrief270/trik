<?php

declare(strict_types=1);

namespace Modules\Inbox\Domain;

/** How urgent a conversation is (#68). */
enum Priority: string
{
    case None = 'none';
    case Low = 'low';
    case High = 'high';
    case Urgent = 'urgent';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p): string => $p->value, self::cases());
    }
}
