<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Contracts;

use Carbon\CarbonImmutable;

/**
 * Where an ad platform's daily spend comes from (#222): Meta, TikTok, Google Ads, Snapchat, or the Fake. One call per
 * account and range; days are the ad account's own days (each platform reports in the account's time zone).
 */
interface AdSpendSource
{
    /** meta | tiktok | google | snapchat */
    public function platform(): string;

    /**
     * Daily spend per ad between two days (inclusive).
     *
     * @return list<AdSpendRow>
     *
     * @throws AdSpendFailed
     */
    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array;
}
