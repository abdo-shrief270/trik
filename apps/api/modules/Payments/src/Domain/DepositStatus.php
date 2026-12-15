<?php

declare(strict_types=1);

namespace Modules\Payments\Domain;

/** requested → paid (a gateway or an agent with a proof) | waived (a person) | expired (nobody paid in time) | cancelled (the order closed). */
enum DepositStatus: string
{
    case Requested = 'requested';
    case Paid = 'paid';
    case Waived = 'waived';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
