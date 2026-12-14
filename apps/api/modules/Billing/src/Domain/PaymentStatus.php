<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
}
