<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/** How a call went (#193). */
enum CallOutcome: string
{
    case NoAnswer = 'no_answer';
    case WrongNumber = 'wrong_number';
    case CallBack = 'call_back';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Refused = 'refused'; // the customer says they never ordered

    /** The call stays in the queue (for another try or the time the customer asked for). */
    public function keepsCall(): bool
    {
        return $this === self::NoAnswer || $this === self::CallBack;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $o): string => $o->value, self::cases());
    }
}
