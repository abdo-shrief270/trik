<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/** When an order was placed, in days that move with the calendar (the shop's own): a saved view asks for "today", not for a date. */
enum PlacedWithin: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case LastWeek = 'last_7_days';

    /** @return array{0: int, 1: int} the first and the last day, in days before today */
    public function daysAgo(): array
    {
        return match ($this) {
            self::Today => [0, 0],
            self::Yesterday => [1, 1],
            self::LastWeek => [6, 0],
        };
    }
}
