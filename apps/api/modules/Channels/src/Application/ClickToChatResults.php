<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\CursorPage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\OrderOutcomes;

/**
 * Click-to-chat numbers for the reports (#128, #129): the analytics read them, nothing here draws a report.
 *  - per chat link (LinkStats): clicks, visitors, conversations started, orders attributed (last touch) and their
 *    delivered revenue;
 *  - per campaign: clicks on its personal tracked links (and who: recognised recipients), conversations from chat links
 *    tied to it, and the orders whose last touch was the campaign (a message, a click, or one of its chat links), with
 *    their delivered revenue. The window is the campaign results report's (#144, `ANALYTICS_ATTRIBUTION_DAYS`).
 */
final class ClickToChatResults
{
    public function __construct(private readonly LinkStats $links, private readonly OrderOutcomes $orders, private readonly ContactDirectory $contacts, private readonly TenantContext $tenant) {}

    /**
     * @param  list<string>  $linkIds
     * @return array<string, array{clicks: int, visitors: int, conversations: int, orders: int, delivered_orders: int, delivered_revenue: int, currency: string|null, attribution_days: int}>
     */
    public function forLinks(array $linkIds): array
    {
        return $this->links->many($linkIds);
    }

    /**
     * @param  list<string>  $campaignIds
     * @return array<string, array{clicks: int, unique_clickers: int, links: list<array{id: string, url: string, clicks: int, unique_clickers: int}>, conversations: int, orders: int, delivered_orders: int, delivered_revenue: int, currency: string|null, window_days: int}>
     */
    public function forCampaigns(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }
        $ids = '{'.implode(',', $campaignIds).'}';
        $ws = $this->tenant->require(); // named in every query, not left to row-level security alone
        $links = $clicks = $people = $conversations = [];
        $groups = array_fill_keys($campaignIds, []);

        foreach (DB::select(
            'select l.campaign_id, l.id, l.url, count(c.id) as clicks, count(distinct c.contact_id) as unique_clickers
             from channels_tracked_links l left join channels_clicks c on c.tracked_link_id = l.id and c.workspace_id = l.workspace_id
             where l.workspace_id = ?::uuid and l.campaign_id = any(?::uuid[]) group by l.campaign_id, l.id, l.url, l.place, l.position order by l.place, l.position',
            [$ws, $ids],
        ) as $r) {
            $links[(string) $r->campaign_id][] = ['id' => (string) $r->id, 'url' => (string) $r->url, 'clicks' => (int) $r->clicks, 'unique_clickers' => (int) $r->unique_clickers];
        }
        foreach (DB::select('select campaign_id, count(*) as n, count(distinct contact_id) as people from channels_clicks where workspace_id = ?::uuid and campaign_id = any(?::uuid[]) and tracked_link_id is not null group by campaign_id', [$ws, $ids]) as $r) {
            $clicks[(string) $r->campaign_id] = (int) $r->n;
            $people[(string) $r->campaign_id] = (int) $r->people;
        }
        foreach (DB::select("select campaign_id, count(distinct contact_id) as n from channels_touches where workspace_id = ?::uuid and campaign_id = any(?::uuid[]) and kind = 'chat_link' group by campaign_id", [$ws, $ids]) as $r) {
            $conversations[(string) $r->campaign_id] = (int) $r->n;
        }
        foreach (DB::select('select campaign_id, order_id from channels_attributions where workspace_id = ?::uuid and campaign_id = any(?::uuid[])', [$ws, $ids]) as $r) {
            $groups[(string) $r->campaign_id][] = (string) $r->order_id;
        }
        $results = $this->orders->totals($groups);

        $out = [];
        foreach ($campaignIds as $id) {
            $out[$id] = [
                'clicks' => $clicks[$id] ?? 0,
                'unique_clickers' => $people[$id] ?? 0,
                'links' => $links[$id] ?? [],
                'conversations' => $conversations[$id] ?? 0,
                ...$results[$id],
                'window_days' => Attribution::windowDays(),
            ];
        }

        return $out;
    }

    /** Who clicked a campaign's tracked links, newest first (recognised recipients only), as an API page. */
    public function clicks(string $campaignId, Request $request): JsonResponse
    {
        $page = DB::table('channels_clicks')
            ->where('campaign_id', $campaignId)->whereNotNull('contact_id')->whereNotNull('tracked_link_id')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), ['id', 'contact_id', 'tracked_link_id', 'created_at'], cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $contactIds = [];
        foreach ($page->items() as $c) {
            $contactIds[] = (string) get_object_vars($c)['contact_id'];
        }
        $names = $this->contacts->find(array_values(array_unique($contactIds)));

        return CursorPage::response($page, function (object $click) use ($names): array {
            $c = get_object_vars($click);

            return [
                'id' => (string) $c['id'],
                'contact_id' => (string) $c['contact_id'],
                'contact_name' => $names[(string) $c['contact_id']]['name'] ?? null,
                'link_id' => (string) $c['tracked_link_id'],
                'at' => CarbonImmutable::parse((string) $c['created_at'])->utc()->toIso8601String(),
            ];
        });
    }
}
