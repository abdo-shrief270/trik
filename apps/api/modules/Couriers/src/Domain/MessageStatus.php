<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/** A delivery update or review request to a customer (couriers_order_messages). */
enum MessageStatus: string
{
    case Scheduled = 'scheduled'; // a review request waiting for its time
    case Sent = 'sent';
    case Skipped = 'skipped';     // not sent, and won't be: opted out, the window closed without a template, turned off…
    case Failed = 'failed';
    case Answered = 'answered';   // the customer rated the order (review requests)
}
