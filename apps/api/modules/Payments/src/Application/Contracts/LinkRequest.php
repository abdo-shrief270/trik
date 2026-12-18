<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

use DateTimeImmutable;

/** What a payment page is for: the link's id is the merchant reference. Amounts in minor units. */
final readonly class LinkRequest
{
    public function __construct(
        public string $linkId,
        public int $amount,
        public string $currency,
        public string $description,
        public string $customerName,
        public string $customerPhone,
        public DateTimeImmutable $expiresAt,
        public string $notificationUrl,
        /** The secret part of Trik's own fake page (real gateways ignore it). */
        public string $token = '',
    ) {}
}
