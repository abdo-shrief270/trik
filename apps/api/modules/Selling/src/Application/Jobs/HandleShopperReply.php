<?php

declare(strict_types=1);

namespace Modules\Selling\Application\Jobs;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Modules\Selling\Application\ShopperReplies;
use Modules\Selling\Domain\ShopperReply;

/** A customer's tap on a selling button or list row, on the queue inside its workspace (never blocking the webhook drain). */
final class HandleShopperReply implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    /** `$messageId`: the tap's inbound message (null for a job queued by the release before: not deduplicated). */
    public function __construct(public readonly string $payload, public readonly string $fromPhone, public readonly ?string $messageId = null) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->fromPhone, $this->messageId ?? null);
    }

    public function handle(ShopperReplies $replies, TenantContext $tenant): void
    {
        $reply = ShopperReply::parse($this->payload);
        // the flag can be turned off between the tap and the job: an old button then does nothing
        if ($reply === null || ! EnsureFeatureEnabled::enabled('chat_commerce', $tenant->require())) {
            return;
        }
        // `?? null`: a job queued by the release before has no messageId (unserialized, uninitialised)
        $outcome = $replies->handle($reply, $this->fromPhone, $this->messageId ?? null);
        Log::info('selling.shopper_reply', ['action' => $reply->action, 'outcome' => $outcome]);
    }
}
