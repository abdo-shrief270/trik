<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use Illuminate\Pagination\Cursor;
use Modules\Addresses\Domain\Currency;
use Modules\MessageCosts\Application\CostReport;
use Modules\Orders\Application\OrderReports;
use Modules\Profit\Application\AdResults;
use Modules\Profit\Application\ProfitReport;
use Modules\Team\Application\Branches;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The reports (#140–#145) in one place, for the API (JSON), the exports and the scheduled emails (CSV rows).
 * Inside the active workspace; days in its time zone.
 */
final class Reports
{
    public const array NAMES = ['dashboard', 'funnel', 'agents', 'campaigns', 'costs'];

    public const array GROUPS = ['source', 'governorate', 'courier', 'agent', 'branch'];

    public function __construct(
        private readonly WorkspaceLocale $locale,
        private readonly Dashboard $dashboard,
        private readonly OrderReports $orders,
        private readonly AgentPerformance $agents,
        private readonly CampaignResults $campaigns,
        private readonly CostReport $costs,
        private readonly ProfitReport $profit,
        private readonly AdResults $ads,
        private readonly Branches $branches,
    ) {}

    public function range(string $workspaceId, ?string $from, ?string $to, int $maxDays = 366): ReportRange
    {
        return ReportRange::of($from, $to, $this->locale->timezone($workspaceId), $maxDays);
    }

    /** @return array<string, mixed> */
    public function dashboard(string $workspaceId, ?string $source): array
    {
        return $this->dashboard->build($workspaceId, $source);
    }

    /**
     * @param  'source'|'governorate'|'courier'|'agent'|'branch'|null  $by
     * @return array<string, mixed>
     */
    public function funnel(ReportRange $range, ?string $by): array
    {
        $f = $this->orders->funnel($range->fromUtc, $range->toUtc, $by);
        $s = $f['stages'];
        $rate = fn (int $a, int $b): ?float => $b > 0 ? round($a / $b, 4) : null;

        return [
            ...$range->toArray(),
            'by' => $by,
            'stages' => $s,
            'rates' => [
                'contacted' => $rate($s['contacted'], $s['placed']),
                'confirmed' => $rate($s['confirmed'], $s['confirmed'] + $s['cancelled']),
                'delivered' => $rate($s['delivered'], $s['shipped']),
                'refused' => $rate($s['refused'], $s['delivered'] + $s['refused']),
            ],
            'groups' => $f['groups'],
        ];
    }

    /**
     * `$revenueOf`: null shows everyone's confirmed revenue; a user id only theirs (AgentPerformance::rows).
     *
     * @return array<string, mixed>
     */
    public function agents(string $workspaceId, ReportRange $range, ?string $only, ?string $revenueOf = null): array
    {
        return [...$range->toArray(), 'scope' => $only === null ? 'all' : 'own', 'agents' => $this->agents->rows($workspaceId, $range, $only, $revenueOf)];
    }

    /** @return list<array<string, mixed>> */
    public function campaigns(ReportRange $range): array
    {
        return $this->campaigns->list($range);
    }

    /** @return array{rows: list<array<string, mixed>>, next: Cursor|null, previous: Cursor|null} */
    public function campaignsPage(ReportRange $range, int $perPage, ?Cursor $cursor): array
    {
        return $this->campaigns->page($range, $perPage, $cursor);
    }

    /** @return array{campaigns: int, sent: int, delivered: int, read: int, failed: int, cost_micros: int, billable: int, free: int} */
    public function campaignsTotals(ReportRange $range): array
    {
        return $this->campaigns->totals($range);
    }

    /** @return array<string, mixed>|null */
    public function campaign(string $workspaceId, string $campaignId, int $days): ?array
    {
        return $this->campaigns->one($workspaceId, $campaignId, $days);
    }

    /**
     * True profit (#223) by day, product, campaign, courier, governorate, source or agent, from the daily rollups.
     *
     * @return array<string, mixed>
     */
    public function profit(string $workspaceId, ReportRange $range, string $by): array
    {
        return [...$range->toArray(), 'by' => $by, 'currency' => $this->locale->get($workspaceId)['currency'],
            ...$this->profit->report($workspaceId, $range->fromDay, $range->toDay, $by)];
    }

    /**
     * Results per ad (#224): conversations, orders, delivered orders and revenue, spend and ROAS.
     *
     * @return array<string, mixed>
     */
    public function ads(string $workspaceId, ReportRange $range): array
    {
        $currency = $this->locale->get($workspaceId)['currency'];

        return [...$range->toArray(), 'currency' => $currency,
            'ads' => $this->ads->report($workspaceId, $currency, $range->fromDay, $range->toDay, $range->fromUtc, $range->toUtc)];
    }

    /** @return array<string, mixed> */
    public function costs(string $workspaceId, ReportRange $range): array
    {
        return [...$range->toArray(), 'currency' => 'USD', ...$this->costs->report($workspaceId, $range->fromDay, $range->toDay)];
    }

    /**
     * A report as a table, for CSV. `$revenueOf`: as agents() (the agents report's confirmed revenue). `$branchNames`: the
     * reader may see the branches (#291); for the others the funnel by branch keeps the ids, as GET /analytics/funnel does.
     *
     * @param  array{from?: string|null, to?: string|null, by?: string|null, source?: string|null}  $filters
     * @return array{columns: list<string>, rows: list<array<string, int|float|string|null>>}
     */
    public function table(string $report, string $workspaceId, array $filters, ?string $revenueOf = null, bool $branchNames = false): array
    {
        $range = fn (int $max = 366): ReportRange => $this->range($workspaceId, $filters['from'] ?? null, $filters['to'] ?? null, $max);
        $usd = fn (int $micros): string => number_format($micros / 1_000_000, 6, '.', '');
        $currency = $this->locale->get($workspaceId)['currency']; // the revenue of every report is in it
        $major = fn (int $minor): string => Currency::plain($minor, $currency);

        switch ($report) {
            case 'dashboard':
                $d = $this->dashboard($workspaceId, $filters['source'] ?? null);
                $rows = array_map(fn (array $p): array => [
                    'period' => $p['key'], 'from' => $p['from'], 'to' => $p['to'], ...$p['orders'],
                    'confirmation_rate' => $p['confirmation_rate'], 'refusal_rate' => $p['refusal_rate'], 'currency' => $p['revenue']['currency'],
                    'revenue_confirmed' => $major($p['revenue']['confirmed_minor']), 'revenue_delivered' => $major($p['revenue']['delivered_minor']),
                    'conversations_started' => $p['conversations']['started'], 'first_responses' => $p['conversations']['first_responses'],
                    'first_response_avg_seconds' => $p['conversations']['first_response_avg_seconds'], 'targets_missed' => $p['conversations']['targets_missed'],
                    'messages' => $p['message_costs']['messages'], 'billable_messages' => $p['message_costs']['billable'], 'free_messages' => $p['message_costs']['free'],
                    'message_cost_usd' => $usd($p['message_costs']['cost_micros']),
                ], $d['periods']);
                break;
            case 'funnel':
                $f = $this->funnel($range(), self::group($filters['by'] ?? null));
                $names = $f['by'] === 'branch' && $branchNames ? $this->branches->names() : []; // a spreadsheet shows the name, not the id
                $rows = [['group' => 'all', ...$f['stages']]];
                foreach ($f['groups'] as $g) {
                    $rows[] = ['group' => $g['key'] === null ? '' : ($names[$g['key']] ?? $g['key']), ...$g['stages']];
                }
                break;
            case 'agents':
                $rows = array_map(fn (array $a): array => [...$a, 'confirmed_revenue' => $a['confirmed_revenue_minor'] === null ? null : $major($a['confirmed_revenue_minor'])],
                    $this->agents($workspaceId, $range(92), null, $revenueOf)['agents']);
                $rows = array_map(function (array $a): array {
                    unset($a['satisfaction'], $a['confirmed_revenue_minor']);

                    return $a;
                }, $rows);
                break;
            case 'campaigns':
                $rows = array_map(fn (array $c): array => [...array_diff_key($c, ['cost_micros' => 1]), 'cost_usd' => $usd($c['cost_micros'])], $this->campaigns($range()));
                break;
            default:
                $c = $this->costs($workspaceId, $range());
                $rows = [['dimension' => 'total', 'key' => 'all', ...$c['totals']]];
                foreach (['category', 'number', 'source', 'market'] as $dim) {
                    foreach ($c['by_'.$dim] as $r) {
                        $rows[] = ['dimension' => $dim, ...$r];
                    }
                }
                foreach ($c['daily'] as $r) {
                    $rows[] = ['dimension' => 'day', 'key' => $r['date'], ...array_diff_key($r, ['date' => 1])];
                }
                $rows = array_map(fn (array $r): array => [...array_diff_key($r, ['cost_micros' => 1]), 'cost_usd' => $usd((int) $r['cost_micros'])], $rows);
        }

        $columns = $rows === [] ? self::emptyColumns($report) : array_keys($rows[0]);

        return ['columns' => array_values(array_map('strval', $columns)), 'rows' => array_values($rows)];
    }

    /** @return 'source'|'governorate'|'courier'|'agent'|'branch'|null */
    public static function group(?string $by): ?string
    {
        return match ($by) {
            'source', 'governorate', 'courier', 'agent', 'branch' => $by,
            default => null,
        };
    }

    /** @return list<string> */
    private static function emptyColumns(string $report): array
    {
        return match ($report) {
            'agents' => ['user_id', 'name', 'conversations_handled', 'messages_sent', 'first_responses', 'first_response_median_seconds', 'resolved', 'resolution_median_seconds', 'targets_missed', 'confirmations', 'confirmed_revenue'],
            'campaigns' => ['campaign_id', 'name', 'status', 'template_category', 'started_at', 'sent', 'delivered', 'read', 'failed', 'billable', 'free', 'cost_usd'],
            default => ['key'],
        };
    }
}
