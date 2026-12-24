<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/**
 * pending → sent (→ sent again for each reminder) → resolved by a reply, by the team, or escalated.
 * `pending` and `sent` are the only states the scheduler acts on.
 */
enum RunStatus: string
{
    case Pending = 'pending';      // waiting to send the first message (within seconds)
    case Sent = 'sent';            // waiting for the customer; next_action_at = reminder or escalation
    case Resolved = 'resolved';    // the customer answered, or the team settled the order
    case Escalated = 'escalated';  // no answer: a person needs to call ("needs a call" on the board)
    case AwaitingAddress = 'awaiting_address'; // the customer tapped Confirm; we asked for the address (#108)
    case AwaitingChange = 'awaiting_change';   // the customer tapped Change; we asked what to change, or for the details (#111)
    case Failed = 'failed';        // could not send, in v1.7.0 and before; now such an order goes to a person (escalated)
    case Skipped = 'skipped';      // not a COD order awaiting confirmation, or the engine is off

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Sent;
    }
}
