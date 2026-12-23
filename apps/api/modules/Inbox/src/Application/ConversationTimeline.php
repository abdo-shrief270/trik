<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ConversationOrderEvents;
use Modules\Orders\Application\ConversationOrders;
use Modules\Payments\Application\ConversationPayments;

/**
 * What the conversation shows between its messages (W1): the customer's order events and their payment requests with
 * today's state, for the time span of a page of messages (as the internal notes). Left out for people who may not see
 * orders; empty for someone who is no customer yet.
 */
final class ConversationTimeline
{
    public function __construct(
        private readonly ConversationCustomer $customers,
        private readonly ConversationOrders $orders,
        private readonly ConversationOrderEvents $events,
        private readonly ConversationPayments $payments,
    ) {}

    /**
     * @param  string|null  $from  after this moment (null: from the start)
     * @param  string|null  $to  not after this moment (null: until now)
     * @param  bool  $empty  a page read backwards: its span was shown already
     * @return array{order_events?: list<array<string, mixed>>, payments?: list<array<string, mixed>>}
     */
    public function page(Conversation $conversation, ?string $from, ?string $to, bool $empty): array
    {
        if (! $this->orders->visible()) {
            return [];
        }
        $contact = $empty ? null : $this->customers->of($conversation);

        return $contact === null ? ['order_events' => [], 'payments' => []] : [
            'order_events' => $this->events->forContact($contact, $from, $to),
            'payments' => $this->payments->forContact($contact, $from, $to),
        ];
    }
}
