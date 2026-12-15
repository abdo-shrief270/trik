<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

/** The API shape of a counters row (`CostTotals`). */
final class CostTotals
{
    /** @return array{messages: int, billable: int, free: int, cost_micros: int} */
    public static function of(mixed $billable, mixed $free, mixed $cost): array
    {
        $b = is_numeric($billable) ? (int) $billable : 0;
        $f = is_numeric($free) ? (int) $free : 0;

        return ['messages' => $b + $f, 'billable' => $b, 'free' => $f, 'cost_micros' => is_numeric($cost) ? (int) $cost : 0];
    }

    /** @return array{messages: int, billable: int, free: int, cost_micros: int} */
    public static function zero(): array
    {
        return self::of(0, 0, 0);
    }
}
