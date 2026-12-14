<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

/** An agent's availability (#86). Only online agents get new conversations. */
enum AgentStatus: string
{
    case Online = 'online';
    case Away = 'away';
    case Offline = 'offline';
}
