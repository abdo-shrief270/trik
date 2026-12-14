<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/** awaiting → completed (the address is on the order), escalated (a person takes it) or cancelled (settled meanwhile). */
enum AddressRequestStatus: string
{
    case Awaiting = 'awaiting';
    case Completed = 'completed';
    case Escalated = 'escalated';
    case Cancelled = 'cancelled';
}
