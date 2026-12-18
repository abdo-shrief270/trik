<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Carbon\CarbonImmutable;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Application\Contracts\AdSpendSource;

/**
 * Deterministic spend for development, tests and the System Lab: never calls a platform. Two campaigns, two ads each;
 * each day's amount comes from a hash of the account, day and ad, so a sync is repeatable. A token starting with "invalid" fails
 * like an expired token.
 */
final class FakeAdSpendSource implements AdSpendSource
{
    public function __construct(private readonly string $platform) {}

    public function platform(): string
    {
        return $this->platform;
    }

    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (str_starts_with($account->accessToken, 'invalid')) {
            throw new AdSpendFailed('token-invalid');
        }
        $rows = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            foreach ([1, 2] as $c) {
                foreach ([1, 2] as $a) {
                    $adId = sprintf('%s-%s-c%d-a%d', $this->platform, $account->externalId, $c, $a);
                    $spend = 1000 + (int) (hexdec(substr(hash('sha256', $adId.'|'.$day->toDateString()), 0, 6)) % 9000);
                    $rows[] = new AdSpendRow(
                        day: $day->toDateString(),
                        campaignId: sprintf('%s-c%d', $account->externalId, $c), campaignName: "Campaign {$c}",
                        adsetId: sprintf('%s-c%d-s1', $account->externalId, $c), adsetName: 'Ad set 1',
                        adId: $adId, adName: "Ad {$c}.{$a}",
                        spend: $spend, impressions: $spend * 3, clicks: intdiv($spend, 50),
                    );
                }
            }
        }

        return $rows;
    }
}
