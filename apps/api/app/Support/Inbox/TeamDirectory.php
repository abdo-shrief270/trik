<?php

declare(strict_types=1);

namespace App\Support\Inbox;

/** Implemented by the Team module: lets the inbox check a team without depending on it (#84). */
interface TeamDirectory
{
    /** Is this a team of the active workspace? */
    public function exists(string $teamId): bool;
}
