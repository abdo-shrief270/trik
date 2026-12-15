<?php

declare(strict_types=1);

namespace App\Support\Limits;

/**
 * The effective value of a per-account limit (#424): the override staff set in Trik HQ, else the plan's value (the daily
 * broadcast limit, where billing is on), else the config default.
 * Implemented by the Platform module; other modules enforce limits through this contract only.
 */
interface AccountLimits
{
    /** @param  string  $subjectId  the workspace or organization id, as $limit->scope() says */
    public function value(Limit $limit, string $subjectId): int;

    /**
     * The effective value and where it comes from: `override` (staff set it in Trik HQ), `plan` (the daily broadcast
     * limit of the workspace's plan, where billing is on: `plan` names it) or `default` (config).
     *
     * @return array{value: int, source: 'override'|'plan'|'default', plan: string|null}
     */
    public function explain(Limit $limit, string $subjectId): array;
}
