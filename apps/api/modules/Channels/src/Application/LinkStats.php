<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\OrderOutcomes;

/**
 * Per chat link numbers (#139, #129), for a page of links in a fixed number of queries: clicks and visitors, the
 * conversations started with the link's ref, and the orders attributed to it with their delivered revenue. The reports
 * reuse it.
 */
final class LinkStats
{
    public function __construct(private readonly OrderOutcomes $orders) {}

    /**
     * @param  list<string>  $linkIds
     * @return array<string, array{clicks: int, visitors: int, conversations: int, orders: int, delivered_orders: int, delivered_revenue: int, currency: string|null}>
     */
    public function many(array $linkIds): array
    {
        if ($linkIds === []) {
            return [];
        }
        $ids = '{'.implode(',', $linkIds).'}';
        $clicks = $visitors = $conversations = [];
        foreach (DB::select('select chat_link_id, count(*) as clicks, count(distinct visitor) as visitors from channels_clicks where chat_link_id = any(?::uuid[]) group by chat_link_id', [$ids]) as $r) {
            $clicks[(string) $r->chat_link_id] = (int) $r->clicks;
            $visitors[(string) $r->chat_link_id] = (int) $r->visitors;
        }
        foreach (DB::select("select chat_link_id, count(distinct contact_id) as n from channels_touches where chat_link_id = any(?::uuid[]) and kind = 'chat_link' group by chat_link_id", [$ids]) as $r) {
            $conversations[(string) $r->chat_link_id] = (int) $r->n;
        }

        $groups = array_fill_keys($linkIds, []);
        foreach (DB::select('select chat_link_id, order_id from channels_attributions where chat_link_id = any(?::uuid[])', [$ids]) as $r) {
            $groups[(string) $r->chat_link_id][] = (string) $r->order_id;
        }
        $results = $this->orders->totals($groups);

        $stats = [];
        foreach ($linkIds as $id) {
            $stats[$id] = ['clicks' => $clicks[$id] ?? 0, 'visitors' => $visitors[$id] ?? 0, 'conversations' => $conversations[$id] ?? 0, ...$results[$id]];
        }

        return $stats;
    }
}
