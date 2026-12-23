<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/** The order groups of the inbox (W1): what an open order waits for. `any` is every open order. */
enum OrderGroup: string
{
    case Any = 'any';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case AwaitingDeposit = 'awaiting_deposit';
    case HighRisk = 'high_risk';
    case NoReply = 'no_reply';
    case DeliveryIssue = 'delivery_issue';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $g): string => $g->value, self::cases());
    }
}
