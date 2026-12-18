<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Contracts;

/** One day of one ad's (or ad set's, or campaign's) spend, as a platform reports it. Spend in the account currency's minor unit. */
final readonly class AdSpendRow
{
    public function __construct(
        public string $day,
        public string $campaignId,
        public ?string $campaignName,
        public string $adsetId,
        public ?string $adsetName,
        public string $adId,
        public ?string $adName,
        public int $spend,
        public int $impressions = 0,
        public int $clicks = 0,
    ) {}
}
