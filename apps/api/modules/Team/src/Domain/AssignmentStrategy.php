<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

/** How new conversations find an agent (#58). */
enum AssignmentStrategy: string
{
    /** Nobody is assigned automatically: the conversation waits in the unassigned queue. */
    case Off = 'off';
    /** In turn: the agent who got a conversation longest ago. */
    case RoundRobin = 'round_robin';
    /** The agent with the fewest open conversations (ties: longest since the last one). */
    case LeastBusy = 'least_busy';
}
