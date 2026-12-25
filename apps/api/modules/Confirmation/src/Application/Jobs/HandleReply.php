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
use Modules\Confirmation\Domain\ReplyAction;

/**
 * A button reply, handled on the queue (never blocking the webhook drain), in the order the customer wrote. `$sentAt`: when
 * they pressed it, by WhatsApp's clock. The last two are null in a job queued by the release before.
 */
final class HandleReply implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $runId, public readonly ReplyAction $action, public readonly string $fromPhone, public readonly ?string $messageId = null, public readonly ?int $sentAt = null) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone, $this->messageId ?? null);
    }

    public function handle(ConfirmationEngine $engine): void
    {
        $engine->reply($this->runId, $this->action, $this->fromPhone, sentAt: $this->sentAt ?? null);
    }
}
