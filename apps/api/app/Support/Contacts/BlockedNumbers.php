<?php

declare(strict_types=1);

namespace App\Support\Contacts;

/**
 * The workspace's block list (#72), for the modules that send on their own (confirmations, courier updates, auto-replies):
 * nothing automatic goes to a blocked customer. Implemented by the Contacts module; reads the active workspace.
 */
interface BlockedNumbers
{
    /** Is the customer with these phone digits (wa_id format) blocked in the active workspace? */
    public function isBlocked(string $phoneDigits): bool;
}
