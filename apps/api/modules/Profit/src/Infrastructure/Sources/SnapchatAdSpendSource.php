<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Carbon\CarbonImmutable;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Application\Contracts\AdSpendSource;

/**
 * Snapchat Ads: the ad account's daily stats broken down per ad (`GET /adaccounts/{id}/stats?granularity=DAY&breakdown=ad`).
 * Spend is in micros of the account's currency; swipes count as clicks. The stats carry ad ids only (no campaign or
 * names): those rows allocate by ad, or blended.
 * Untested against the live API: built from Snap's documentation, tested with HTTP fakes only.
 */
final class SnapchatAdSpendSource implements AdSpendSource
{
    public function platform(): string
    {
        return 'snapchat';
    }

    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $url = rtrim((string) config('profit.snapchat.base_url'), '/').'/adaccounts/'.rawurlencode($account->externalId).'/stats';
        $json = HttpSpend::send(fn () => HttpSpend::client()->withToken($account->accessToken)->get($url, [
            'granularity' => 'DAY', 'breakdown' => 'ad', 'fields' => 'impressions,swipes,spend',
            'start_time' => $from->startOfDay()->toIso8601String(), 'end_time' => $to->addDay()->startOfDay()->toIso8601String(),
        ]))->json();
        $rows = [];
        foreach ((array) ($json['timeseries_stats'] ?? []) as $series) {
            $ads = is_array($series) ? ($series['timeseries_stat']['breakdown_stats']['ad'] ?? []) : [];
            foreach ((array) $ads as $ad) {
                if (! is_array($ad)) {
                    continue;
                }
                foreach ((array) ($ad['timeseries'] ?? []) as $point) {
                    if (! is_array($point) || ! is_string($point['start_time'] ?? null)) {
                        continue;
                    }
                    $stats = is_array($point['stats'] ?? null) ? $point['stats'] : [];
                    $rows[] = new AdSpendRow(
                        day: substr($point['start_time'], 0, 10),
                        campaignId: '', campaignName: null, adsetId: '', adsetName: null,
                        adId: HttpSpend::id($ad['id'] ?? ''), adName: null,
                        spend: HttpSpend::micros($stats['spend'] ?? 0, $account->currency),
                        impressions: HttpSpend::count($stats['impressions'] ?? 0), clicks: HttpSpend::count($stats['swipes'] ?? 0),
                    );
                }
            }
        }

        return $rows;
    }
}
