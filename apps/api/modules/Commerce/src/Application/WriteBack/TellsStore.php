<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Throwable;

/**
 * What the write-back jobs share. Writes about one order take turns (a lock per order), so a payment is recorded on the
 * items already written and two workers never do the same thing; each write first reads what the store has, so a retry
 * after an answer that never came finds the change made. Whatever ends without the store having it is on the timeline.
 *
 * Used by jobs with `$workspaceId`, `$orderId` and `$what`, InteractsWithQueue.
 */
trait TellsStore
{
    /** @param callable(): void $write */
    private function inTurn(callable $write): void
    {
        // longer than a job may run ($timeout, 60 seconds): a dead worker's lock ends by itself
        $lock = Cache::lock('commerce-writes:'.$this->orderId, 70);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }
        try {
            $write();
        } finally {
            $lock->release();
        }
    }

    private function refused(string $orderId, string $store, WriteRefused $e): void
    {
        OrderTimeline::add($orderId, 'store_update_failed', null, ['store' => $store, 'what' => $this->what, 'reason' => $e->reason, 'error' => mb_substr($e->getMessage(), 0, 300)]);
    }

    /** A store that isn't connected any more still ships from its own screen: other goods or money than agreed is said. */
    private function disconnected(?Store $store, OrderSnapshot $order): void
    {
        if ($store !== null && $store->setting('write_'.$this->what) && ($this->what === 'payment' ? $order->amountPaid > 0 : $this->what === 'items')) {
            $this->refused($order->id, (string) $order->source, new WriteRefused(WriteRefused::DISCONNECTED, 'The store is not connected.'));
        }
    }

    /** The queue gave up: every retry was refused, throttled or unanswered. Nobody else would tell the seller. */
    public function failed(?Throwable $e): void
    {
        if ($e instanceof StoreCallFailed && $e->unauthorized) {
            return; // the store is shown as disconnected
        }
        app(TenantContext::class)->run($this->workspaceId, function (): void {
            $order = app(OrderReader::class)->find($this->orderId);
            if ($order !== null) {
                $this->refused($order->id, (string) $order->source, new WriteRefused(WriteRefused::NO_ANSWER, 'The store did not take the change after several tries.'));
            }
        });
    }

    /**
     * The store's own webhooks from before a change Trik made, still on their way, are older than the change: they no longer
     * put the old items back. The webhook the change itself sends is newer, and is imported.
     */
    private static function supersede(string $storeId, string $externalId, ?string $updatedAt): void
    {
        $at = $updatedAt === null ? false : strtotime($updatedAt);
        if ($at !== false) {
            DB::table('commerce_order_versions')->where('store_id', $storeId)->where('external_id', $externalId)
                ->where('source_updated_at', '<', $before = gmdate('Y-m-d H:i:sP', $at - 1))->update(['source_updated_at' => $before]);
        }
    }
}
