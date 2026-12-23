<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\MessageCosts\Application\CostReport;
use Modules\MessageCosts\Application\LocalEstimate;
use Modules\WhatsApp\Application\BroadcastCounts;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Campaign results (#144): WhatsApp's counters per broadcast, the cost from the cost meter, and for one campaign what
 * its recipients did within N days after their message: replied (an inbound message), opted out (marketing consent
 * withdrawn) and ordered (orders placed, last touch, not exclusive). The attribution is a read-only report query over
 * other modules' tables (sends, messages, consents, orders), bounded to the campaign's window so partitions prune.
 */
final class CampaignResults
{
    public function __construct(
        private readonly CampaignDirectory $campaigns,
        private readonly BroadcastStats $stats,
        private readonly CostReport $costs,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * A page of the period's campaigns, newest first.
     *
     * @return array{rows: list<array<string, mixed>>, next: Cursor|null, previous: Cursor|null} the `CampaignResultSummary` rows
     */
    public function page(ReportRange $range, int $perPage = 100, ?Cursor $cursor = null): array
    {
        $page = $this->campaigns->startedBetween($range->fromUtc, $range->toUtc, $perPage, $cursor);
        [$next, $previous] = [$page->nextCursor(), $page->previousCursor()];
        $campaigns = array_values($page->items());
        $ids = array_column($campaigns, 'id');
        $stats = $this->stats->many($ids);
        $costs = $this->costs->broadcasts($ids);

        return ['rows' => array_map(fn (array $c): array => $this->summary($c, $stats, $costs), $campaigns), 'next' => $next, 'previous' => $previous];
    }

    /** @return list<array<string, mixed>> every campaign of the period (the CSV and the scheduled report) */
    public function list(ReportRange $range): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->page($range, 100, $cursor);
            array_push($rows, ...$page['rows']);
            $cursor = $page['next'];
        } while ($cursor !== null);

        return $rows;
    }

    /**
     * The whole period in one line, whatever the page shows: summed from every campaign's counters, as the CSV does.
     *
     * @return array{campaigns: int, sent: int, delivered: int, read: int, failed: int, cost_micros: int, billable: int, free: int} the `CampaignResultTotals`
     */
    public function totals(ReportRange $range): array
    {
        $rows = $this->list($range);
        $sum = fn (string $key): int => (int) array_sum(array_column($rows, $key));

        return ['campaigns' => count($rows), 'sent' => $sum('sent'), 'delivered' => $sum('delivered'), 'read' => $sum('read'), 'failed' => $sum('failed'),
            'cost_micros' => $sum('cost_micros'), 'billable' => $sum('billable'), 'free' => $sum('free')];
    }

    /** @return array<string, mixed>|null the `CampaignResult`, null when there is no such campaign */
    public function one(string $workspaceId, string $campaignId, int $days): ?array
    {
        $campaign = $this->campaigns->find($campaignId);
        if ($campaign === null) {
            return null;
        }
        $summary = $this->summary($campaign, $this->stats->many([$campaignId]), $this->costs->broadcasts([$campaignId]));
        $currency = $this->locale->get($workspaceId)['currency'];
        $a = $campaign['started_at'] === null ? null : DB::selectOne(self::ATTRIBUTION, [$workspaceId, $campaignId, $days, $days, $currency, $days, $days]);
        $orders = (int) ($a->orders ?? 0);

        return [
            ...$summary,
            'attribution_days' => $days,
            'replied' => (int) ($a->replied ?? 0),
            'opted_out' => (int) ($a->opted_out ?? 0),
            'orders' => $orders,
            'revenue_minor' => (int) ($a->revenue ?? 0),
            'currency' => $currency,
            'cost_per_order_micros' => $orders > 0 ? intdiv($summary['cost_micros'], $orders) : null,
            'local_estimate' => LocalEstimate::egp($summary['cost_micros']),
        ];
    }

    /**
     * @param  array{id: string, name: string, status: string, template_category: string|null, started_at: string|null}  $c
     * @param  array<string, BroadcastCounts>  $stats
     * @param  array<string, array{billable: int, free: int, cost_micros: int}>  $costs
     * @return array<string, mixed>
     */
    private function summary(array $c, array $stats, array $costs): array
    {
        $s = $stats[$c['id']] ?? null;
        $cost = $costs[$c['id']] ?? ['billable' => 0, 'free' => 0, 'cost_micros' => 0];

        return [
            'campaign_id' => $c['id'],
            'name' => $c['name'],
            'status' => $c['status'],
            'template_category' => $c['template_category'],
            'started_at' => $c['started_at'],
            'sent' => $s === null ? 0 : $s->sent + $s->delivered + $s->read,
            'delivered' => $s === null ? 0 : $s->delivered + $s->read,
            'read' => $s === null ? 0 : $s->read,
            'failed' => $s === null ? 0 : $s->failed,
            'cost_micros' => $cost['cost_micros'],
            'billable' => $cost['billable'],
            'free' => $cost['free'],
        ];
    }

    /**
     * Per recipient the first moment their message went out; then, inside [that moment, + N days): an inbound message,
     * a marketing opt-out, orders. Each join is bounded by the window's first and last moments (partition pruning on
     * the messages, index ranges elsewhere). Row-level security keeps it in the workspace.
     */
    private const string ATTRIBUTION = <<<'SQL'
        with p as (select ?::uuid as ws),
        s as materialized (
            select contact_phone, min(coalesce(sent_at, created_at)) as at
            from whatsapp_broadcast_sends where workspace_id = (select ws from p) and broadcast_id = ?::uuid and status in ('sent', 'delivered', 'read')
            group by contact_phone
        ),
        w as (select min(at) as lo, max(at) + make_interval(days => ?) as hi from s),
        replied as (
            select count(distinct s.contact_phone) as n from s
            join whatsapp_messages m on m.workspace_id = (select ws from p) and m.contact_phone = s.contact_phone and m.direction = 'in'
             and m.created_at >= s.at and m.created_at < s.at + make_interval(days => ?)
            where m.created_at >= (select lo from w) and m.created_at < (select hi from w)
        ),
        orders as (
            select count(*) as n, coalesce(sum(o.total) filter (where o.currency = ?), 0) as revenue from (
                select distinct o.id, o.total, o.currency from s
                join orders_orders o on o.workspace_id = (select ws from p) and o.customer_phone = s.contact_phone and o.placed_at >= s.at and o.placed_at < s.at + make_interval(days => ?)
                where o.placed_at >= (select lo from w) and o.placed_at < (select hi from w)
            ) o
        ),
        opted as (
            select count(distinct c.id) as n from s
            join contacts_contacts c on c.workspace_id = (select ws from p) and c.phone = s.contact_phone
            join contacts_consents k on k.workspace_id = c.workspace_id and k.contact_id = c.id and k.purpose = 'marketing' and k.status = 'revoked'
             and k.created_at >= s.at and k.created_at < s.at + make_interval(days => ?)
            where k.created_at >= (select lo from w) and k.created_at < (select hi from w)
        )
        select (select n from replied) as replied, (select n from orders) as orders, (select revenue from orders) as revenue, (select n from opted) as opted_out
        SQL;
}
