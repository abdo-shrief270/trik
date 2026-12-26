<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ConfirmationEngine;

/**
 * The customer wrote while the ladder waited (#194): stop reminding, a person takes it. Not unique, for the reason HandleFailedSend
 * gives: a second one finds the run answered and does nothing.
 */
final class CustomerAnswered implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $runId, public readonly ?string $fromPhone = null, public readonly ?string $messageId = null) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone ?? null, $this->messageId ?? null);
    }

    public function handle(ConfirmationEngine $engine): void
    {
        $engine->customerAnswered($this->runId);
    }
}
