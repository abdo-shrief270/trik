<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;

/** How often the plan's price is charged: every month, or a year up front (#292). Usage is always counted monthly. */
enum Interval: string
{
    case Month = 'month';
    case Year = 'year';

    public function after(CarbonImmutable $start): CarbonImmutable
    {
        return $this === self::Year ? $start->addYearNoOverflow() : $start->addMonthNoOverflow();
    }
}
