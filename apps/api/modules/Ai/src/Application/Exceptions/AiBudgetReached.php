<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Exceptions;

use RuntimeException;

/** The workspace spent its monthly AI budget: no model call until next month or a higher budget (409 `ai-budget-reached`). */
final class AiBudgetReached extends RuntimeException
{
    public function __construct(public readonly int $spentMicros, public readonly int $budgetMicros)
    {
        parent::__construct('This month\'s AI budget is spent.');
    }
}
