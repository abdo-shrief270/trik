<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use Modules\Confirmation\Application\Jobs\HandleReply;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Contacts\Domain\StopWords;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;

/** Wires the engine to orders and to WhatsApp replies (both events arrive inside the workspace). */
final class Listeners
{
    public function __construct(private readonly ConfirmationEngine $engine, private readonly AddressCapture $capture) {}

    public function orderChanged(OrderChanged $event): void
    {
        if ($event->change === 'created') {
            $this->engine->start($event->orderId);
        } elseif ($event->change === 'address_fixed' && $event->actorId !== null) {
            $this->engine->addressFixedByPerson($event->orderId);
        } elseif ($event->change === 'status_changed' && $event->to !== null && ! $event->to->isPendingConfirmation()) {
            $this->engine->settled($event->orderId);
        }
    }

    /**
     * Customers' texts and location pins, a whole webhook batch at once (in the drain's transaction, set-based: one
     * query for the batch): replies to an address request get a job each (#108). A stop word is not an address: no
     * follow-up goes to someone who just asked us to stop (Contacts records the opt-out).
     */
    public function messagesLogged(MessagesLogged $event): void
    {
        $inbound = [];
        foreach ($event->messages as $m) {
            if ($m->direction === Direction::Inbound && ($m->type === 'location' || ($m->type === 'text' && ! StopWords::matches($m->preview)))) {
                $inbound[] = ['message_id' => $m->messageId, 'phone' => $m->contactPhone];
            }
        }
        $this->capture->routeReplies($inbound);
    }

    public function messageReceived(MessageReceived $event): void
    {
        $parsed = ReplyAction::parse($event->message->replyId);

        if ($parsed !== null) {
            HandleReply::dispatch($parsed[1], $parsed[0], $event->message->from);
        }
    }
}
