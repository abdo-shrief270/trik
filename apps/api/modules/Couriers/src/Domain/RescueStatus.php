<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/** Where a delivery rescue (#196) stands. */
enum RescueStatus: string
{
    /** waiting for quiet hours to end */
    case Scheduled = 'scheduled';
    /** asked; waiting for the customer's answer */
    case Sent = 'sent';
    /** not sent: no number, the window closed without a template, opted out… (`reason`) */
    case Skipped = 'skipped';
    /** the customer chose to correct the address; their next message is read as the address */
    case AwaitingAddress = 'awaiting_address';
    /** the courier has the new day */
    case Rescheduled = 'rescheduled';
    /** the courier has the corrected address */
    case AddressUpdated = 'address_updated';
    /** the courier could not take the answer, or the address was unclear: a person takes over */
    case NeedsAgent = 'needs_agent';
    /** no answer in time */
    case Expired = 'expired';
    /** the shipment moved on (delivered, returned, another attempt) before an answer */
    case Closed = 'closed';

    public function isOpen(): bool
    {
        return in_array($this, [self::Scheduled, self::Sent, self::AwaitingAddress], true);
    }
}
