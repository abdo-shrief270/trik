<?php

declare(strict_types=1);

namespace Modules\Compliance\Domain;

/** How the seller verified that a direct privacy request comes from the customer it names (#293). */
enum Verification: string
{
    /** The customer asked in their own WhatsApp chat with the seller: Trik checks they wrote from that number lately. */
    case WhatsAppChat = 'whatsapp_chat';

    /** By email, matched to the customer's email the seller holds; the reference says how. */
    case Email = 'email';

    /** An identity document or order details checked; the reference says what. */
    case Document = 'document';

    /** In person, at a shop or on delivery; the reference says who checked. */
    case InPerson = 'in_person';

    public function needsReference(): bool
    {
        return $this !== self::WhatsAppChat;
    }
}
