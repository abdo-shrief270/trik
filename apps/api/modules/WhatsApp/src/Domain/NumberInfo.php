<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * A number as its provider reports it (#54). Meta's values as they come: quality GREEN / YELLOW / RED / UNKNOWN, tier
 * TIER_250 … TIER_UNLIMITED (MessagingTier), throughput STANDARD / HIGH, name status APPROVED / PENDING_REVIEW /
 * DECLINED…, status CONNECTED / FLAGGED / RESTRICTED…
 */
final readonly class NumberInfo
{
    public function __construct(
        public string $displayPhoneNumber,
        public ?string $verifiedName = null,
        public ?string $qualityRating = null,
        public ?string $messagingLimit = null,
        public ?string $throughputLevel = null,
        public ?string $nameStatus = null,
        public ?string $status = null,
    ) {}
}
