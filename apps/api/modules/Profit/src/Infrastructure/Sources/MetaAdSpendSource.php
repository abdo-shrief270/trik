<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Carbon\CarbonImmutable;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Application\Contracts\AdSpendSource;

/**
 * Meta (Facebook and Instagram) ads: the Marketing API's insights of the ad account, per ad and day
 * (`GET /act_{id}/insights?level=ad&time_increment=1`). Spend is a decimal string in the account's currency.
 * Pages follow the `after` cursor on the same URL (never the `next` link the response carries).
 * Untested against the live API: built from Meta's documentation, tested with HTTP fakes only.
 */
final class MetaAdSpendSource implements AdSpendSource
{
    public function platform(): string
    {
        return 'meta';
    }

    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $url = rtrim((string) config('profit.meta.base_url'), '/').'/act_'.rawurlencode($account->externalId).'/insights';
        $query = [
            'level' => 'ad', 'time_increment' => 1, 'limit' => 500,
            'time_range' => json_encode(['since' => $from->toDateString(), 'until' => $to->toDateString()], JSON_THROW_ON_ERROR),
            'fields' => 'campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,spend,impressions,clicks,date_start',
        ];
        $rows = [];
        for ($page = 0; $page < HttpSpend::MAX_PAGES; $page++) {
            $json = HttpSpend::send(fn () => HttpSpend::client()->withToken($account->accessToken)->get($url, $query))->json();
            if (! is_array($json['data'] ?? null)) {
                throw new AdSpendFailed('bad-response');
            }
            foreach ($json['data'] as $r) {
                if (! is_array($r) || ! is_string($r['date_start'] ?? null)) {
                    continue;
                }
                $rows[] = new AdSpendRow(
                    day: substr($r['date_start'], 0, 10),
                    campaignId: HttpSpend::id($r['campaign_id'] ?? ''), campaignName: HttpSpend::text($r['campaign_name'] ?? null),
                    adsetId: HttpSpend::id($r['adset_id'] ?? ''), adsetName: HttpSpend::text($r['adset_name'] ?? null),
                    adId: HttpSpend::id($r['ad_id'] ?? ''), adName: HttpSpend::text($r['ad_name'] ?? null),
                    spend: HttpSpend::major($r['spend'] ?? 0, $account->currency),
                    impressions: HttpSpend::count($r['impressions'] ?? 0), clicks: HttpSpend::count($r['clicks'] ?? 0),
                );
            }
            $after = $json['paging']['cursors']['after'] ?? null;
            if (! isset($json['paging']['next']) || ! is_string($after) || $after === '') {
                break;
            }
            $query['after'] = $after;
        }

        return $rows;
    }
}
