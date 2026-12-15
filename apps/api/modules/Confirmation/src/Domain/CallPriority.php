<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/**
 * Where a call stands in the queue (#193): the order's value (1 point per 100 EGP, up to 50), the risk score halved
 * (up to 50) and the waiting time (1 point per 10 minutes, up to 50); a callback that is due comes first (+100).
 * `CallQueue::PRIORITY_SQL` is the same rule in SQL (a test checks both agree).
 */
final class CallPriority
{
    public static function of(int $orderTotal, ?int $riskScore, int $waitedSeconds, bool $callbackDue): int
    {
        return min(intdiv(max(0, $orderTotal), 10000), 50)
            + intdiv(max(0, min(100, $riskScore ?? 0)), 2)
            + min(intdiv(max(0, $waitedSeconds), 600), 50)
            + ($callbackDue ? 100 : 0);
    }
}
