<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Carbon\CarbonImmutable;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Application\Contracts\AdSpendSource;

/**
 * TikTok for Business: the integrated report per ad and day (`GET /report/integrated/get/`, `data_level=AUCTION_AD`,
 * header `Access-Token`). TikTok answers HTTP 200 with its own `code` (0 is success; 40001/40100–40105 are token
 * problems, 40100 and 51021 throttling).
 * Untested against the live API: built from TikTok's documentation, tested with HTTP fakes only.
 */
final class TikTokAdSpendSource implements AdSpendSource
{
    public function platform(): string
    {
        return 'tiktok';
    }

    public function spend(AdAccountRef $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $url = rtrim((string) config('profit.tiktok.base_url'), '/').'/report/integrated/get/';
        $rows = [];
        for ($page = 1; $page <= HttpSpend::MAX_PAGES; $page++) {
            $json = HttpSpend::send(fn () => HttpSpend::client()->withHeaders(['Access-Token' => $account->accessToken])->get($url, [
                'advertiser_id' => $account->externalId, 'report_type' => 'BASIC', 'data_level' => 'AUCTION_AD',
                'dimensions' => json_encode(['ad_id', 'stat_time_day']),
                'metrics' => json_encode(['spend', 'impressions', 'clicks', 'campaign_id', 'campaign_name', 'adgroup_id', 'adgroup_name', 'ad_name']),
                'start_date' => $from->toDateString(), 'end_date' => $to->toDateString(), 'page' => $page, 'page_size' => 1000,
            ]))->json();
            $code = (int) ($json['code'] ?? -1);
            if ($code !== 0) {
                throw match (true) {
                    in_array($code, [40001, 40101, 40102, 40104, 40105], true) => new AdSpendFailed('token-invalid'),
                    in_array($code, [40100, 51021], true) => new AdSpendFailed('rate-limited', true),
                    default => new AdSpendFailed('bad-response'),
                };
            }
            foreach ((array) ($json['data']['list'] ?? []) as $r) {
                $d = is_array($r) && is_array($r['dimensions'] ?? null) ? $r['dimensions'] : [];
                $m = is_array($r) && is_array($r['metrics'] ?? null) ? $r['metrics'] : [];
                if (! is_string($d['stat_time_day'] ?? null)) {
                    continue;
                }
                $rows[] = new AdSpendRow(
                    day: substr($d['stat_time_day'], 0, 10),
                    campaignId: HttpSpend::id($m['campaign_id'] ?? ''), campaignName: HttpSpend::text($m['campaign_name'] ?? null),
                    adsetId: HttpSpend::id($m['adgroup_id'] ?? ''), adsetName: HttpSpend::text($m['adgroup_name'] ?? null),
                    adId: HttpSpend::id($d['ad_id'] ?? ''), adName: HttpSpend::text($m['ad_name'] ?? null),
                    spend: HttpSpend::major($m['spend'] ?? 0, $account->currency),
                    impressions: HttpSpend::count($m['impressions'] ?? 0), clicks: HttpSpend::count($m['clicks'] ?? 0),
                );
            }
            if ($page >= (int) ($json['data']['page_info']['total_page'] ?? 1)) {
                break;
            }
        }

        return $rows;
    }
}
