<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Features\Features;
use Illuminate\Support\Str;
use Modules\Automations\Application\Jobs\HandleInbound;
use Modules\Automations\Application\Jobs\HandleOrderEvent;
use Modules\Automations\Application\Jobs\HandleTagged;
use Modules\Automations\Domain\TriggerType;
use Modules\Inbox\Application\Events\ConversationTagged;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;

/**
 * Wires the triggers (all events arrive inside their workspace). On the webhook path (CustomersWrote, after the batch
 * commits) the work is the feature check and the cached index (no query on a hit, one on a miss), keywords matched in
 * memory; one job per customer whose message matched, in their line (Queue\Turn): their messages are answered in order.
 */
final class Listeners
{
    public function customersWrote(CustomersWrote $event): void
    {
        if (! Features::enabled('automations', $event->workspaceId)) {
            return;
        }
        $index = InboundMatches::index($event->workspaceId); // once for the batch
        if ($index === []) {
            return;
        }
        foreach ($event->conversations as $wrote) {
            $matches = InboundMatches::for($event->workspaceId, $wrote->text, $wrote->opened, $wrote->replyId, $index);
            if ($matches !== []) {
                HandleInbound::dispatch([['contact_id' => $wrote->contactId, 'conversation_id' => $wrote->conversationId, 'number_id' => $wrote->numberId,
                    'message_id' => $wrote->messageId, 'reply_id' => $wrote->replyId, 'matches' => $matches]], $wrote->phone);
            }
        }
    }

    public function orderChanged(OrderChanged $event): void
    {
        if (! Features::enabled('automations', $event->workspaceId)) {
            return;
        }
        $trigger = match (true) {
            $event->change === 'created' => TriggerType::OrderCreated,
            $event->change !== 'status_changed' => null,
            $event->to === OrderStatus::Confirmed => TriggerType::OrderConfirmed,
            $event->to === OrderStatus::Shipped => TriggerType::OrderShipped,
            $event->to === OrderStatus::Delivered => TriggerType::OrderDelivered,
            $event->to === OrderStatus::Returned => TriggerType::OrderRefused,
            $event->to === OrderStatus::Cancelled => TriggerType::OrderCancelled,
            default => null,
        };
        $starts = $trigger !== null && AutomationIndex::forTriggers($event->workspaceId, [$trigger]) !== [];
        $exits = $event->change === 'created' && AutomationIndex::exitsOnOrder($event->workspaceId);
        if ($starts || $exits) {
            HandleOrderEvent::dispatch($event->orderId, $starts ? $trigger?->value : null, $exits)->afterCommit();
        }
    }

    /** A courier's delivery status (#568): out for delivery, or a failed attempt (each event its own trigger key: a parcel goes out again after a failed attempt). */
    public function deliveryChanged(OrderDeliveryChanged $event): void
    {
        $trigger = match ($event->status) {
            DeliveryStatus::OutForDelivery => TriggerType::OrderOutForDelivery,
            DeliveryStatus::FailedAttempt => TriggerType::OrderDeliveryFailed,
            default => null,
        };
        if ($trigger === null || ! Features::enabled('automations', $event->workspaceId)
            || AutomationIndex::forTriggers($event->workspaceId, [$trigger]) === []) {
            return;
        }
        HandleOrderEvent::dispatch($event->orderId, $trigger->value, false, ':'.Str::uuid7())->afterCommit();
    }

    public function conversationTagged(ConversationTagged $event): void
    {
        if ($event->origin === 'automation' || ! Features::enabled('automations', $event->workspaceId)) {
            return; // an automation's own tag never starts another automation (no storms)
        }
        foreach (AutomationIndex::forTriggers($event->workspaceId, [TriggerType::ContactTagged]) as $a) {
            if (in_array($a['params']['tag_id'] ?? null, $event->tagIds, true)) {
                HandleTagged::dispatch($event->conversationId, $event->tagIds);

                return;
            }
        }
    }
}
