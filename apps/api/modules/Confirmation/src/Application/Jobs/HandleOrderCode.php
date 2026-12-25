<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Confirmation\Application\ShopperCodes;

/**
 * A message from a shop's thank-you page ("Confirm on WhatsApp"), on the queue. The customer may be faster than the
 * store's webhook: while the order isn't here yet the job tries again, for about 25 minutes. The message's text stays
 * out of the queue: only its hash.
 */
final class HandleOrderCode implements InOrder, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use WaitsItsTurn;

    private const array WAIT_SECONDS = [10, 20, 30, 60, 120, 300, 900];

    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(
        public readonly string $code,
        public readonly string $textHash,
        public readonly string $fromPhone,
        public readonly string $numberId,
        public readonly int $receivedAt,
        public readonly ?string $messageId = null,
    ) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone, $this->messageId ?? null);
    }

    public function handle(ShopperCodes $codes): void
    {
        $wait = self::WAIT_SECONDS[$this->attempts() - 1] ?? null;
        if ($codes->confirm($this->code, $this->textHash, $this->fromPhone, $this->numberId, $this->receivedAt) === 'no_order' && $wait !== null) {
            $this->yieldsTurn = true; // the shop's order may be minutes away: the customer's next messages don't wait for it
            $this->release($wait);
        }
    }
}
