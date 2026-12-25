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

/** The corrected address a customer wrote after a failed attempt (#196). */
final class HandleRescueAddress implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $rescueId, public readonly string $messageId, public readonly ?string $fromPhone = null) {}

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new TakeTurn, new FailOnException([UnreadableSecret::class])];
    }

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone ?? null, $this->messageId);
    }

    public function handle(Rescues $rescues): void
    {
        $rescues->addressReply($this->rescueId, $this->messageId);
    }
}
