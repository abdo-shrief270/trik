<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Events;

use DateTimeInterface;

/**
 * An outgoing message that reached the customer's phone for the first time (Meta bills on delivery). The pricing
 * fields are Meta's `pricing` object from the status webhook; null when the status had none (Lab, Fake).
 */
final readonly class DeliveredMessage
{
    /** @param 'campaign'|'automatic'|'agent'|'api' $source */
    public function __construct(
        public string $numberId,
        public string $contactPhone,
        public DateTimeInterface $at,
        public string $source,
        public bool $template,
        public ?string $broadcastId = null,
        public ?string $pricingCategory = null,
        public ?bool $pricingBillable = null,
        public ?string $pricingType = null,
        public ?string $pricingSubtype = null,
    ) {}
}
