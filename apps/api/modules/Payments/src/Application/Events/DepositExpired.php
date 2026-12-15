<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Events;

/** Nobody paid a deposit in time (published after commit): the confirmation engine puts the order in the call queue. */
final readonly class DepositExpired
{
    public function __construct(public string $workspaceId, public string $orderId, public string $depositId) {}
}
