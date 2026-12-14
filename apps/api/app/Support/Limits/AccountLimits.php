<?php

declare(strict_types=1);

namespace App\Support\Limits;

/**
 * The effective value of a per-account limit (#424): the override staff set in Trik HQ, else the config default.
 * Implemented by the Platform module; other modules enforce limits through this contract only.
 */
interface AccountLimits
{
    /** @param  string  $subjectId  the workspace or organization id, as $limit->scope() says */
    public function value(Limit $limit, string $subjectId): int;
}
