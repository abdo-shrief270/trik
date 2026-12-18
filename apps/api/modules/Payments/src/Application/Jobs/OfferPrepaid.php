<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Orders\Application\OrderTimeline;
use Modules\Payments\Application\PaymentLinks;

/**
 * The prepaid offer right after a confirmation (#189, `prepaid.on_confirm`): a discounted link on the seller's gateway,
 * sent in chat. Queued after commit inside the order's workspace; once per order. Nothing is offered when the order
 * has nothing left to pay, no gateway is connected, or a prepaid link is open already (recorded on the timeline).
 */
final class OfferPrepaid implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 2;

    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [60];

    public function __construct(public readonly string $orderId) {}

    public function uniqueId(): string
    {
        return 'prepaid-offer:'.$this->orderId;
    }

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(PaymentLinks $links): void
    {
        try {
            $links->create($this->orderId, 'prepaid', null, true, null);
        } catch (Problem $e) {
            if ($e->status >= 500) {
                throw $e; // the gateway was down: tried once more
            }
            OrderTimeline::add($this->orderId, 'prepaid_offer_skipped', null, ['reason' => $e->problemCode]);
        }
    }
}
