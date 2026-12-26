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
        public ?int $riskScore = null,
        /** held by a risk action or a check (#190, #198): no confirmation until a person releases it */
        public bool $held = false,
        /** requested, paid, waived or null (#191) */
        public ?string $depositStatus = null,
        public int $codAmount = 0,
        /** @var list<string> what the duplicate and fake checks found (#198) */
        public array $checks = [],
        public ?string $riskAction = null,
        public ?string $ownerId = null,
        public ?string $governorate = null,
        /** when it was delivered (a returned order without it was refused at the door) */
        public ?DateTimeInterface $deliveredAt = null,
        /** why it is in "needs a call", while it is */
        public ?string $needsCallReason = null,
        /** what the customer has paid so far through Trik: `codAmount` is the rest */
        public int $amountPaid = 0,
        /** given for paying online; the store's own total doesn't have it */
        public int $paidDiscount = 0,
        /** a person changed its items (#111) */
        public bool $itemsEdited = false,
        /** a person sold it knowing its stock is short (#199) */
        public bool $stockAccepted = false,
    ) {}

    /** The address must be fixed before the order can go out: flagged, missing, or a low confidence. */
    public function needsAddress(): bool
    {
        return $this->nextAction === 'fix_address';
    }

    /** What the courier asks the customer for; of an order paid already, its total. */
    public function amountDue(): int
    {
        return $this->isCod() ? max(0, $this->total - $this->amountPaid) : $this->total;
    }

    public function isCod(): bool
    {
        return $this->paymentMethod === 'cod';
    }
}
