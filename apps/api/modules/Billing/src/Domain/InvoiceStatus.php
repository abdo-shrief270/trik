<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/** open: issued, not paid yet; paid; void: cancelled by Trik (replaced, or staff); uncollectible: written off. */
enum InvoiceStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Void = 'void';
    case Uncollectible = 'uncollectible';
}
