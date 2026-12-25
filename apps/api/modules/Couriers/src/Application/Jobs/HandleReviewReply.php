<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Domain\ReviewRating;

/** A customer's answer to a review request (#114), handled on the queue, never inside the webhook drain. */
final class HandleReviewReply implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $messageId, public readonly string $rating, public readonly string $from, public readonly ?string $inboundId = null) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->from, $this->inboundId ?? null);
    }

    public function handle(CustomerUpdates $updates): void
    {
        $updates->reviewAnswered($this->messageId, ReviewRating::from($this->rating), $this->from);
    }
}
