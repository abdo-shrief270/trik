<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;

/**
 * The one place a yes becomes a confirmed order. Whatever brought it (a button, the address sent after Confirm, the AI
 * agent, a call, a paid deposit), the same checks run on the locked order, in this order:
 *  1. the order is on hold, or its address needs a fix: nothing more is asked of the customer (409, a person);
 *  2. the seller's risk line (#190), on the score as it is now: hold it, or a call;
 *  3. the deposit (#191): asked for, and the order waits for it;
 *  4. confirmed.
 * Two answers at the same moment (or a retried job) wait for each other: the second finds the order settled.
 *
 * What a person confirms on purpose (the order page, the board, their Google Sheet) and what the store itself says
 * don't come here: ManageOrder still refuses a flagged address, a hold and an unpaid deposit.
 */
final class ConfirmOrder
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly RiskActions $risk,
        private readonly DepositFlow $deposits,
        private readonly StockCheck $stock,
    ) {}

    /**
     * The customer said yes. A hold or a call hands the order to a person here; a Problem changes nothing.
     *
     * @param  string|null  $note  on the timeline (`ai_agent`)
     * @param  bool  $addressChanged  the address was fixed a moment ago: the order is scored again first
     * @return 'confirmed'|'deposit'|'hold'|'call'|'stock'|'settled' `stock`: something it needs isn't there; `settled`: it no longer waits for a yes, nothing was done
     */
    public function byCustomer(string $orderId, ?string $note = null, bool $addressChanged = false): string
    {
        return DB::transaction(function () use ($orderId, $note, $addressChanged): string {
            [$run, $order] = $this->lock($orderId);
            if ($order === null || ! $order->status->isPendingConfirmation()) {
                $confirmed = $order?->status === OrderStatus::Confirmed;
                if ($run !== null && $run->status !== RunStatus::Resolved) {
                    $this->closeRun($run, $confirmed ? 'confirmed' : 'settled_elsewhere'); // so another tap isn't answered again
                }

                return $confirmed ? 'confirmed' : 'settled';
            }
            $this->assertReady($order);
            if ($order->riskAction === 'call' && ($order->needsCallReason === 'risk_call' || $run?->outcome === 'risk_call')) {
                // the risk line sent it to a call nobody made yet: a second yes doesn't get round it
                if ($run !== null && $run->status !== RunStatus::Escalated) {
                    app(ConfirmationEngine::class)->handOver($run, $order, 'risk_call');
                }

                return 'call';
            }
            $stopped = $this->riskStops($run, $order, $addressChanged);
            if ($stopped !== null) {
                return $stopped;
            }
            $order = $this->orders->find($order->id) ?? $order; // with the risk action it may just have got
            if ($this->stockStops($run, $order, tell: $note !== 'ai_agent')) { // before any deposit: nobody pays for what isn't there
                return 'stock';
            }
            if ($order->depositStatus === 'requested') {
                if ($run?->status->isOpen() === true) {
                    $this->closeRun($run, 'deposit_requested'); // the team asked for it already: no more reminders to confirm
                }

                return 'deposit';
            }
            if ($this->deposits->needed($order)) {
                $this->closeRun($run, 'deposit_requested');
                $this->deposits->request($order, 'whatsapp', null);

                return 'deposit';
            }
            $this->closeRun($run, 'confirmed'); // first, so the "order settled" listener finds nothing open
            $this->manage->moveById($order->id, OrderStatus::Confirmed, null, 'whatsapp', $note);

            return 'confirmed';
        });
    }

    /**
     * The customer said yes on a call (#193). A person spoke to them, so the risk line isn't asked again.
     *
     * @return 'confirmed'|'deposit'
     */
    public function byCall(OrderSnapshot $order, string $actorId): string
    {
        return DB::transaction(function () use ($order, $actorId): string {
            [$run, $locked] = $this->lock($order->id);
            $order = $locked ?? $order;
            if ($order->status->isPendingConfirmation()) {
                $this->assertReady($order);
                if ($this->deposits->needed($order)) {
                    if ($run?->status->isOpen() === true) {
                        $this->closeRun($run, 'deposit_requested'); // no reminder to confirm while they are asked to pay
                    }
                    $this->deposits->request($order, 'call', $actorId);

                    return 'deposit';
                }
            }
            $this->manage->moveById($order->id, OrderStatus::Confirmed, $actorId, 'call');

            return 'confirmed';
        });
    }

    /**
     * The deposit was paid (Payments): the order is confirmed when that was all it waited for. True when it was.
     *
     * @param  'whatsapp'|'agent'  $channel
     */
    public function afterDeposit(string $orderId, ?string $actorId, string $channel): bool
    {
        return DB::transaction(function () use ($orderId, $actorId, $channel): bool {
            [$run, $order] = $this->lock($orderId);
            if ($order === null || $order->status !== OrderStatus::AwaitingDeposit || $order->held || $order->addressNeedsFix) {
                return false;
            }
            if ($this->riskStops($run, $order, false) !== null || $this->stockStops($run, $order, tell: true)) {
                return false;
            }
            $this->manage->moveById($order->id, OrderStatus::Confirmed, $actorId, $channel);

            return true;
        });
    }

    /**
     * The order and its run, locked until the transaction ends: always the run, then the order, then its call, so two
     * paths never hold what the other waits for.
     *
     * @return array{0: ConfirmationRun|null, 1: OrderSnapshot|null}
     */
    public function lock(string $orderId): array
    {
        $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();

        return [$run, $this->orders->findForUpdate($orderId)];
    }

    private function assertReady(OrderSnapshot $order): void
    {
        if ($order->held) {
            throw Problem::conflict('order-on-hold', 'This order is on hold. Release it before confirming.');
        }
        if ($order->addressNeedsFix) {
            throw Problem::conflict('address-needs-fix', 'Fix the delivery address before confirming this order.');
        }
    }

    /** @return 'hold'|'call'|null the risk action that stopped the order (a person has it now) */
    private function riskStops(?ConfirmationRun $run, OrderSnapshot $order, bool $again): ?string
    {
        $action = $this->risk->apply($order, scoreNow: true, again: $again); // the score's job may not have run yet
        if ($action !== 'hold' && $action !== 'call') {
            return null;
        }
        app(ConfirmationEngine::class)->handOver($run, $order, 'risk_'.$action); // app(): the engine holds this class

        return $action;
    }

    /**
     * Something in the order isn't there (#199): a person decides, and the customer hears honestly that it is being checked,
     * once (the AI agent tells them itself). True when it stopped the order.
     */
    private function stockStops(?ConfirmationRun $run, OrderSnapshot $order, bool $tell): bool
    {
        $missing = $this->stock->missing($order);
        if ($missing === []) {
            return false;
        }
        $first = ! OrderTimeline::has($order->id, 'stock_short');
        if ($first) {
            OrderTimeline::add($order->id, 'stock_short', null, ['items' => $missing]);
        }
        if ($order->needsCallReason !== 'out_of_stock' && $run?->outcome !== 'out_of_stock') {
            app(ConfirmationEngine::class)->handOver($run, $order, 'out_of_stock'); // app(): the engine holds this class
        }
        if ($first && $tell) {
            app(ConfirmationEngine::class)->checkingStock($order, $missing);
        }

        return true;
    }

    private function closeRun(?ConfirmationRun $run, string $outcome): void
    {
        $run?->fill(['status' => RunStatus::Resolved, 'outcome' => $outcome, 'next_action_at' => null, 'resolved_at' => now()])->save();
    }
}
