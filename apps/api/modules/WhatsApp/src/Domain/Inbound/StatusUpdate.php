<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Inbound;

use Modules\WhatsApp\Domain\MessageStatus;

final readonly class StatusUpdate implements InboundEvent
{
    /** @param list<array<string, mixed>> $errors */
    public function __construct(
        public string $businessPhoneNumberId,
        public string $messageId,
        public MessageStatus $status,
        public string $recipient,
        public int $timestamp,
        public array $errors = [],
        public ?string $pricingCategory = null,
        /** Meta's `pricing.billable`: null when the status carries no pricing (Lab, Fake, old statuses). */
        public ?bool $pricingBillable = null,
        /** Meta's `pricing.type` (`regular`, `free_customer_service`, `free_entry_point`) and `pricing.subtype` (`free_tier`). */
        public ?string $pricingType = null,
        public ?string $pricingSubtype = null,
        /** When the free time after an ad ends (Unix seconds): Meta says it in the `sent` status of a message inside it. */
        public ?int $freeUntil = null,
    ) {}

    public function phoneNumberId(): string
    {
        return $this->businessPhoneNumberId;
    }
}
