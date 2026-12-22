<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Application\OrderSources;
use Modules\Orders\Application\OrderOutcomes;

/**
 * Results per ad (#224): which ad or post started conversations (Meta's Click-to-WhatsApp referral, kept by Channels),
 * the orders attributed to it (last touch, #129), how many were delivered and their revenue, the ad's spend in the
 * period (imported, in the workspace's currency) and ROAS = delivered revenue ÷ spend. An ad with spend but no
 * conversation is listed too (ROAS 0). Revenue counts orders in the workspace's currency only.
 */
final class AdResults
{
    public function __construct(private readonly OrderSources $sources, private readonly OrderOutcomes $outcomes) {}

    /** @return list<array<string, mixed>> */
    public function report(string $workspaceId, string $currency, string $fromDay, string $toDay, CarbonImmutable $fromUtc, CarbonImmutable $toUtc): array
    {
        $ads = $this->sources->ads($fromUtc, $toUtc);
        $spend = [];
        foreach (DB::select(
            "select s.ad_id, max(s.platform) as platform, max(s.ad_name) as ad_name, max(s.campaign_id) as campaign_id, max(s.campaign_name) as campaign_name,
                    sum(s.spend_converted)::bigint as spend, count(*) filter (where s.spend_converted is null) as unconverted,
                    sum(s.impressions)::bigint as impressions, sum(s.clicks)::bigint as clicks
             from profit_ad_spend s where s.workspace_id = ?::uuid and s.ad_id <> '' and s.day between ?::date and ?::date and ".CountedSpend::SQL.'
             group by s.ad_id order by 6 desc nulls last limit 1000',
            [$workspaceId, $fromDay, $toDay],
        ) as $r) {
            $spend[(string) $r->ad_id] = $r;
        }
        $groups = [];
        foreach ($ads as $id => $a) {
            $groups[$id] = $a['order_ids'];
        }
        $totals = $this->outcomes->totals($groups);

        $out = [];
        foreach (array_unique([...array_keys($ads), ...array_keys($spend)]) as $id) {
            $id = (string) $id;
            $a = $ads[$id] ?? null;
            $s = $spend[$id] ?? null;
            $t = $totals[$id] ?? ['orders' => 0, 'delivered_orders' => 0, 'delivered_revenue' => 0, 'currency' => null];
            $revenue = $t['currency'] === null || $t['currency'] === $currency ? $t['delivered_revenue'] : 0;
            $cost = $s === null ? 0 : (int) $s->spend;
            $out[] = [
                'ad_id' => $id,
                'platform' => $s !== null ? (string) $s->platform : ($a !== null ? 'meta' : null),
                'source_type' => $a['source_type'] ?? null,
                'headline' => $a['headline'] ?? null,
                'source_url' => $a['source_url'] ?? null,
                'ad_name' => $s?->ad_name,
                'campaign_id' => $s === null || $s->campaign_id === '' ? null : (string) $s->campaign_id,
                'campaign_name' => $s?->campaign_name,
                'conversations' => $a['conversations'] ?? 0,
                'orders' => $t['orders'],
                'delivered_orders' => $t['delivered_orders'],
                'delivered_revenue' => $revenue,
                'spend' => $cost,
                'spend_complete' => $s === null || (int) $s->unconverted === 0,
                'impressions' => $s === null ? 0 : (int) $s->impressions,
                'clicks' => $s === null ? 0 : (int) $s->clicks,
                'roas' => $cost > 0 ? round($revenue / $cost, 4) : null,
                'cost_per_delivered' => $cost > 0 && $t['delivered_orders'] > 0 ? intdiv($cost, $t['delivered_orders']) : null,
            ];
        }
        usort($out, fn (array $x, array $y): int => [$y['delivered_revenue'], $y['spend'], $x['ad_id']] <=> [$x['delivered_revenue'], $x['spend'], $y['ad_id']]);

        return $out;
    }
}
