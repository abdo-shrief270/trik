<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Application\Jobs\HandleOrderCode;
use Modules\Confirmation\Application\Jobs\HandleReply;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Contacts\Domain\StopWords;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderChangeDecided;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;
use Modules\Payments\Application\Events\DepositConfirmedOrder;
use Modules\Payments\Application\Events\DepositExpired;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\MessageStatus;

/** Wires the engine to orders and to WhatsApp replies (both events arrive inside the workspace). */
final class Listeners
{
    public function __construct(private readonly ConfirmationEngine $engine) {}

    /** A person approved a customer's change (#111): the customer hears about it, on the queue after commit. */
    public function orderChangeDecided(OrderChangeDecided $event): void
    {
        if ($event->approved && $event->notify) {
            Jobs\NotifyChangeApproved::dispatch($event->orderId, $event->actorId)->afterCommit();
        }
    }

    public function orderChanged(OrderChanged $event): void
    {
        if ($event->change === 'created') {
            $this->engine->start($event->orderId);
        } elseif ($event->change === 'address_fixed' && $event->actorId !== null) {
            $this->engine->addressFixedByPerson($event->orderId);
        } elseif ($event->change === 'status_changed' && $event->to !== null && ! $event->to->isPendingConfirmation()) {
            $this->engine->settled($event->orderId);
            if ($event->to === OrderStatus::Confirmed && $event->origin === null) {
                $this->confirmedShort($event);
            }
        }
    }

    /** A person confirmed it on purpose (the order page, the board, a call): never stopped, but not silent either (#199). */
    private function confirmedShort(OrderChanged $event): void
    {
        $order = app(OrderReader::class)->find($event->orderId);
        $missing = $order === null ? [] : app(StockCheck::class)->missing($order);
        if ($missing !== []) {
            OrderTimeline::add($event->orderId, 'confirmed_short', $event->actorId, ['items' => $missing]);
        }
    }

    /**
     * Customers' texts and location pins, a whole webhook batch at once (in the drain's transaction, set-based: one
     * query for the batch): replies to an address request (#108) and the words of a change request (#111) get a job each. A stop word is not an address: no
     * follow-up goes to someone who just asked us to stop (Contacts records the opt-out). Static, and the engine is only built for who needs
     * it: building it took longer than the rest of a small batch.
     */
    public static function messagesLogged(MessagesLogged $event): void
    {
        $inbound = [];
        $texts = [];
        foreach ($event->messages as $m) {
            if ($m->direction === Direction::Inbound && ($m->type === 'location' || ($m->type === 'text' && ! StopWords::matches($m->preview)))) {
                $inbound[] = ['message_id' => $m->messageId, 'phone' => $m->contactPhone, 'type' => $m->type];
                $texts[] = ['message_id' => $m->messageId, 'text' => $m->type === 'text' ? $m->preview : null];
            }
        }
        $yes = array_any($texts, fn (array $m): bool => ShopperCodes::in($m['text']) !== null) ? app(ShopperCodes::class)->confirming($texts) : []; // from the shop's thank-you page: an answer of its own, none of the below
        $inbound = array_values(array_filter($inbound, fn (array $m): bool => ! in_array($m['message_id'], $yes, true)));
        $taken = AddressCapture::routeReplies(array_map(fn (array $m): array => ['message_id' => $m['message_id'], 'phone' => $m['phone']], $inbound));
        $taken = [...$taken, ...ChangeFlow::routeReplies($inbound)]; // the words of a change request (#111)
        if ($inbound === [] || ! EnsureFeatureEnabled::enabled('confirmation_ladder', $event->workspaceId)) {
            return;
        }
        app(ConfirmationEngine::class)->routeCustomerTexts($inbound, $taken); // any other text stops the ladder's reminders (#194)
    }

    /**
     * A message failed (#194, #198). Only failures are looked at (rare), and only a run's last message counts: one
     * indexed query, then a job after commit, inside the message's workspace. Whatever the ladder's flag says: an order
     * whose customer can't be reached on WhatsApp never waits for reminders that would fail too.
     */
    public function messageStatusChanged(MessageStatusChanged $event): void
    {
        if ($event->status !== MessageStatus::Failed) {
            return;
        }
        app(TenantContext::class)->run($event->workspaceId, function () use ($event): void {
            $runId = ConfirmationRun::query()->where('last_message_id', $event->messageId)->value('id');
            if ($runId !== null) {
                Jobs\HandleFailedSend::dispatch((string) $runId, $event->messageId)->afterCommit();
            }
        });
    }

    /** The deposit was all the order waited for: the customer hears it is confirmed. */
    public function depositConfirmedOrder(DepositConfirmedOrder $event): void
    {
        app(TenantContext::class)->run($event->workspaceId, fn () => $this->engine->confirmedByDeposit($event->orderId));
    }

    /** Nobody paid a deposit in time (Payments): a person calls (#191, #193). */
    public function depositExpired(DepositExpired $event): void
    {
        app(TenantContext::class)->run($event->workspaceId, fn () => $this->engine->depositExpired($event->orderId));
    }

    /** Static: called for every customer message in the webhook drain, and most are none of ours (building the engine for each took most of a batch's time). */
    public static function messageReceived(MessageReceived $event): void
    {
        $parsed = ReplyAction::parse($event->message->replyId);

        if ($parsed !== null) {
            HandleReply::dispatch($parsed[1], $parsed[0], $event->message->from, $event->messageId, $event->writtenAt());

            return;
        }
        // "Confirm on WhatsApp" on the shop's thank-you page; a chat link's code is Channels' (the job finds nothing); null where the store pages are off
        $code = ShopperCodes::in($event->message->text);
        if ($code !== null) {
            HandleOrderCode::dispatch($code, ShopperCodes::fingerprint((string) $event->message->text), $event->message->from, $event->numberId, now()->getTimestamp(), $event->messageId);
        }
    }
}
