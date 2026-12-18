<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/**
 * What a gateway reports: a link paid, failed or refunded, with what it moved (checked against the link). `eventKey`
 * is unique per gateway event (a redelivery is applied once).
 */
final readonly class GatewayEvent
{
    public const string PAID = 'paid';

    public const string FAILED = 'failed';

    public const string REFUNDED = 'refunded';

    /** @param self::PAID|self::FAILED|self::REFUNDED $type */
    public function __construct(
        public string $eventKey,
        public string $linkId,
        public string $type,
        public ?string $transactionId,
        public ?int $amount,
        public ?string $currency,
    ) {}
}
