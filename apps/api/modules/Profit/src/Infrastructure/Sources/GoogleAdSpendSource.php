<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Carbon\CarbonImmutable;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Application\Contracts\AdSpendSource;

/**
 * Google Ads: a GAQL search per ad and day (`POST /customers/{id}/googleAds:search`) with the OAuth token and Trik's
 * developer token (`PROFIT_GOOGLE_ADS_DEVELOPER_TOKEN`; without one, Google accounts can only import CSV). Cost is in
 * micros of the account's currency. The dates come from validated days, never from input text.
 * Untested against the live API: built from Google's documentation, tested with HTTP fakes only.
 */
final class GoogleAdSpendSource implements AdSpendSource
{
    public function platform(): string
    {
        return 'google';
    }

    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $developer = config('profit.google.developer_token');
        if (! is_string($developer) || $developer === '') {
            throw new AdSpendFailed('not-configured');
        }
        $url = rtrim((string) config('profit.google.base_url'), '/').'/customers/'.rawurlencode($account->externalId).'/googleAds:search';
        $body = ['query' => sprintf(
            "SELECT segments.date, campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.name, metrics.cost_micros, metrics.impressions, metrics.clicks FROM ad_group_ad WHERE segments.date BETWEEN '%s' AND '%s'",
            $from->toDateString(), $to->toDateString(),
        )];
        $rows = [];
        for ($page = 0; $page < HttpSpend::MAX_PAGES; $page++) {
            $json = HttpSpend::send(fn () => HttpSpend::client()->withToken($account->accessToken)->withHeaders(['developer-token' => $developer])->post($url, $body))->json();
            foreach ((array) ($json['results'] ?? []) as $r) {
                if (! is_array($r) || ! is_string($r['segments']['date'] ?? null)) {
                    continue;
                }
                $rows[] = new AdSpendRow(
                    day: substr($r['segments']['date'], 0, 10),
                    campaignId: HttpSpend::id($r['campaign']['id'] ?? ''), campaignName: HttpSpend::text($r['campaign']['name'] ?? null),
                    adsetId: HttpSpend::id($r['adGroup']['id'] ?? ''), adsetName: HttpSpend::text($r['adGroup']['name'] ?? null),
                    adId: HttpSpend::id($r['adGroupAd']['ad']['id'] ?? ''), adName: HttpSpend::text($r['adGroupAd']['ad']['name'] ?? null),
                    spend: HttpSpend::micros($r['metrics']['costMicros'] ?? 0, $account->currency),
                    impressions: HttpSpend::count($r['metrics']['impressions'] ?? 0), clicks: HttpSpend::count($r['metrics']['clicks'] ?? 0),
                );
            }
            $next = $json['nextPageToken'] ?? null;
            if (! is_string($next) || $next === '') {
                break;
            }
            $body['pageToken'] = $next;
        }

        return $rows;
    }
}
