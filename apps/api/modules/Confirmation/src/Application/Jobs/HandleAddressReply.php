<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\AddressCapture;

/** A customer's reply to an address request (#108), read on the queue, never inside the webhook drain. */
final class HandleAddressReply implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $requestId, public readonly string $messageId, public readonly ?string $fromPhone = null) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone ?? null, $this->messageId);
    }

    public function handle(AddressCapture $capture): void
    {
        $capture->reply($this->requestId, $this->messageId);
    }
}
