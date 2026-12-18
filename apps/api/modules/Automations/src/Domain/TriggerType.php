<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * What starts an automation (#246, #247, #131, #240). Inbound triggers come from a customer's message (one webhook batch
 * at a time); order triggers from Orders' changes; the cart and the inactive customer from the minute tick.
 */
enum TriggerType: string
{
    case MessageReceived = 'message_received';
    case Keyword = 'keyword';
    case CampaignReply = 'campaign_reply';
    /** A customer chose a reply button or a list row (#66): by its id, or any. */
    case ButtonReply = 'button_reply';
    case OrderCreated = 'order_created';
    case OrderConfirmed = 'order_confirmed';
    case OrderShipped = 'order_shipped';
    case OrderDelivered = 'order_delivered';
    case OrderRefused = 'order_refused';
    case OrderCancelled = 'order_cancelled';
    /** the courier says the parcel is out for delivery (Couriers, #568) */
    case OrderOutForDelivery = 'order_out_for_delivery';
    /** the courier could not deliver: a failed attempt (Couriers, #568); each attempt starts its own run */
    case OrderDeliveryFailed = 'order_delivery_failed';
    case CartAbandoned = 'cart_abandoned';
    case ContactTagged = 'contact_tagged';
    case CustomerInactive = 'customer_inactive';

    /** A customer's message starts it: never while a confirmation waits for that customer. */
    public function isInbound(): bool
    {
        return in_array($this, [self::MessageReceived, self::Keyword, self::CampaignReply, self::ButtonReply], true);
    }

    public function isOrder(): bool
    {
        return str_starts_with($this->value, 'order_');
    }

    /** Found by the minute tick rather than by an event. */
    public function isScheduled(): bool
    {
        return $this === self::CartAbandoned || $this === self::CustomerInactive;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t): string => $t->value, self::cases());
    }
}
