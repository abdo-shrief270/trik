<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Domain\AdSourceUrl;

/**
 * Where orders came from, for the true profit and ad results (#220, #224, Profit module): each order's attribution
 * (last touch, #129) with its ad id and, for a chat link, the link's UTM campaign. And per ad: the conversations it
 * started and the orders it brought. Active workspace only, named in every query (not left to row-level security alone).
 */
final class OrderSources
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  list<string>  $orderIds
     * @return array<string, array{kind: string, ad_id: string|null, chat_link_id: string|null, campaign_id: string|null, utm_campaign: string|null}>
     */
    public function forOrders(array $orderIds): array
    {
        $out = [];
        foreach (array_chunk($orderIds, 5000) as $chunk) {
            foreach (DB::select(
                "select a.order_id, a.kind, a.ad_source_id, a.chat_link_id, a.campaign_id, l.utm->>'campaign' as utm_campaign
                 from channels_attributions a left join channels_chat_links l on l.id = a.chat_link_id and l.workspace_id = a.workspace_id
                 where a.workspace_id = ?::uuid and a.order_id = any(?::uuid[])",
                [$this->tenant->require(), '{'.implode(',', $chunk).'}'],
            ) as $r) {
                $out[(string) $r->order_id] = [
                    'kind' => (string) $r->kind,
                    'ad_id' => is_string($r->ad_source_id) && $r->ad_source_id !== '' ? $r->ad_source_id : null,
                    'chat_link_id' => $r->chat_link_id === null ? null : (string) $r->chat_link_id,
                    'campaign_id' => $r->campaign_id === null ? null : (string) $r->campaign_id,
                    'utm_campaign' => is_string($r->utm_campaign) && trim($r->utm_campaign) !== '' ? mb_substr(trim($r->utm_campaign), 0, 100) : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Per ad or post (Meta's referral `source_id`), between two instants: the people whose conversation it started, its
     * type (ad or post), its latest headline and URL, and the ids of the orders attributed to it (placed in the range).
     *
     * @return array<string, array{source_type: string|null, headline: string|null, source_url: string|null, conversations: int, order_ids: list<string>}>
     */
    public function ads(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $range = [$this->tenant->require(), $from->format(DATE_ATOM), $to->format(DATE_ATOM)];
        $out = [];
        foreach (DB::select(
            "select ad->>'source_id' as ad_id, count(distinct contact_id) as people,
                    (array_agg(ad->>'source_type' order by at desc))[1] as source_type,
                    (array_agg(ad->>'headline' order by at desc))[1] as headline,
                    (array_agg(ad->>'source_url' order by at desc))[1] as source_url
             from channels_touches
             where workspace_id = ?::uuid and kind = 'ad' and ad->>'source_id' is not null and at >= ?::timestamptz and at < ?::timestamptz
             group by 1 order by 2 desc limit 1000",
            $range,
        ) as $r) {
            $out[(string) $r->ad_id] = [
                'source_type' => is_string($r->source_type) ? $r->source_type : null,
                'headline' => is_string($r->headline) ? $r->headline : null,
                'source_url' => AdSourceUrl::https($r->source_url), // a link only when it is https
                'conversations' => (int) $r->people,
                'order_ids' => [],
            ];
        }
        foreach (DB::select(
            "select ad_source_id, order_id from channels_attributions
             where workspace_id = ?::uuid and kind = 'ad' and ad_source_id is not null and placed_at >= ?::timestamptz and placed_at < ?::timestamptz",
            $range,
        ) as $r) {
            $out[(string) $r->ad_source_id] ??= ['source_type' => null, 'headline' => null, 'source_url' => null, 'conversations' => 0, 'order_ids' => []];
            $out[(string) $r->ad_source_id]['order_ids'][] = (string) $r->order_id;
        }

        return $out;
    }
}
