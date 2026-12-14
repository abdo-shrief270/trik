<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;

/** What other modules get to read of an order. */
final readonly class OrderSnapshot
{
    public function __construct(
        public string $id,
        public string $contactId,
        public string $number,
        public OrderStatus $status,
        public string $paymentMethod,
        public string $customerPhone,
        public ?string $customerName,
        public int $total,
        public string $currency,
        public bool $addressNeedsFix,
        public ?DateTimeInterface $placedAt = null,
        public ?string $source = null,
        public ?string $externalId = null,
        /** @var array<string, string|null> the structured address (Address::toArray) */
        public array $address = [],
        public bool $addressFixed = false,
        public ?int $addressConfidence = null,
        /** fix_address, confirm, resend_deposit_link or null (Domain\NextAction) */
        public ?string $nextAction = null,
        public ?string $courier = null,
        public ?string $trackingNumber = null,
        public ?string $trackingUrl = null,
        public ?DeliveryStatus $deliveryStatus = null,
    ) {}

    /** The address must be fixed before the order can go out: flagged, missing, or a low confidence. */
    public function needsAddress(): bool
    {
        return $this->nextAction === 'fix_address';
    }

    public function isCod(): bool
    {
        return $this->paymentMethod === 'cod';
    }
}
