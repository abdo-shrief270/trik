<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/** A customer's request to change an order (#111): collecting their words → pending a person → approved / rejected. */
enum ChangeRequestStatus: string
{
    case Collecting = 'collecting'; // the customer chose what to change; we wait for their message
    case Pending = 'pending';       // a person reviews it
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';   // the order was settled or the customer never wrote

    public function isOpen(): bool
    {
        return $this === self::Collecting || $this === self::Pending;
    }
}
