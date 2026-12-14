<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/**
 * What a message is for, as Meta's template categories split it. Marketing needs the customer's opt-in; utility
 * (order updates and the like) may go to existing customers without one, except those who opted out.
 */
enum ConsentPurpose: string
{
    case Marketing = 'marketing';
    case Utility = 'utility';
}
