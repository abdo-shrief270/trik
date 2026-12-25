<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Queue\InOrder;
use App\Support\Queue\TakeTurn;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Couriers\Application\Rescues;

/** A customer's button on a delivery rescue (#196), handled on the queue, never inside the webhook drain. */
final class HandleRescueReply implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $rescueId, public readonly string $choice, public readonly string $from, public readonly ?string $messageId = null, public readonly ?int $sentAt = null) {}

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new TakeTurn, new FailOnException([UnreadableSecret::class])];
    }

    public function turn(): ?Turn
    {
        return Turn::customer($this->from, $this->messageId ?? null);
    }

    public function handle(Rescues $rescues): void
    {
        $rescues->answer($this->rescueId, $this->choice, $this->from, $this->sentAt ?? null);
    }
}
