<?php

declare(strict_types=1);

namespace Modules\Selling\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Selling\Application\OrderForm;

/**
 * The deposit of an order form (#112), a few minutes after the order: only when the request that made the order died before
 * it asked, else nothing. Without it that order would wait for a deposit nobody was ever asked for.
 */
final class AskFormDeposit implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public readonly string $cartId, public readonly int $amount, public readonly ?string $actorId) {}

    public function handle(OrderForm $form): void
    {
        $form->askLeftDeposit($this->cartId, $this->amount, $this->actorId);
    }
}
