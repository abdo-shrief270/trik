<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

use Modules\Addresses\Domain\Address;

/** What the team should do next with an order, shown on the order bar in chat (#105). */
enum NextAction: string
{
    case FixAddress = 'fix_address';
    case Confirm = 'confirm';
    case ResendDepositLink = 'resend_deposit_link';

    public static function for(OrderStatus $status, Address $address, bool $needsFix, ?int $confidence = null, int $lowBelow = 60): ?self
    {
        if (! $status->isPendingConfirmation()) {
            return null;
        }

        // flagged by an agent, nothing to deliver to at all, or an address the normaliser can't place (#110: a raw
        // address couriers can read scores well; the structured form is required only when the score is low)
        if ($needsFix || ($address->raw === null && ! $address->isDeliverable()) || ($confidence !== null && $confidence < $lowBelow)) {
            return self::FixAddress;
        }

        return $status === OrderStatus::AwaitingDeposit ? self::ResendDepositLink : self::Confirm;
    }
}
