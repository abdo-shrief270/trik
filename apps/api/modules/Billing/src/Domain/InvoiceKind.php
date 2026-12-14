<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * - subscription: a term's price (in advance), with the past month's overage (in arrears);
 * - start: the first term after the trial or after choosing a plan again (paid at once, the term starts when paid);
 * - proration: an upgrade's difference for the rest of the term;
 * - overage: a month's orders past the bundle on an annual plan (the price was paid for the year).
 */
enum InvoiceKind: string
{
    case Subscription = 'subscription';
    case Start = 'start';
    case Proration = 'proration';
    case Overage = 'overage';
}
