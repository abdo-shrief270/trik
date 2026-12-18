<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Tenancy\TenantContext;
use Modules\MessageCosts\Application\CostReport;
use Modules\Orders\Application\OrderReports;
use Modules\Workspaces\Application\WorkspaceData;
use Modules\Workspaces\Application\WorkspaceDirectory;

/**
 * The organization report (#372, ADR 0012 §3): orders, confirmation, delivery and refusal rates and message costs per
 * brand, side by side, for the organization's workspaces the viewer belongs to **and** may see reports in
 * (`analytics.reports.view` there): an agent in a brand doesn't get its numbers through the organization. Read in the
 * read-only organization context (`TenantContext::runReadOnly`): row-level security limits every query to those
 * workspaces, writes are impossible, and the brands are read together on their shared shard (one funnel query grouped
 * by workspace, one cost query per brand).
 */
final class OrganizationReport
{
    public function __construct(
        private readonly WorkspaceDirectory $directory,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly TenantContext $tenant,
        private readonly OrderReports $orders,
        private readonly CostReport $costs,
    ) {}

    /** @return array<string, mixed> */
    public function brands(string $organizationId, string $userId, ReportRange $range): array
    {
        $mine = array_values(array_filter($this->directory->forUser($userId), fn (WorkspaceData $w): bool => $w->organizationId === $organizationId));
        $visible = array_values(array_filter($mine, function (WorkspaceData $w) use ($userId): bool {
            $access = $this->permissions->access($w->id, $userId);

            return $access !== null && $this->registry->allows($access->grants, 'analytics.reports.view');
        }));
        $empty = array_fill_keys(['placed', 'contacted', 'confirmed', 'shipped', 'delivered', 'refused', 'cancelled'], 0);
        $out = [...$range->toArray(), 'brands' => [], 'totals' => null, 'hidden' => count($mine) - count($visible)];
        if ($visible === []) {
            return [...$out, 'totals' => ['stages' => $empty, 'rates' => self::rates($empty), 'message_costs' => ['messages' => 0, 'billable' => 0, 'free' => 0, 'cost_micros' => 0]]];
        }

        $ids = array_map(fn (WorkspaceData $w): string => $w->id, $visible);
        [$funnel, $costs] = $this->tenant->runReadOnly($ids, function () use ($range, $ids): array {
            $costs = [];
            foreach ($ids as $id) {
                $costs[$id] = $this->costs->total($id, $range->fromDay, $range->toDay);
            }

            return [$this->orders->funnel($range->fromUtc, $range->toUtc, 'workspace'), $costs];
        });

        $byWorkspace = [];
        foreach ($funnel['groups'] as $g) {
            $byWorkspace[(string) $g['key']] = $g['stages'];
        }
        $totalCosts = ['messages' => 0, 'billable' => 0, 'free' => 0, 'cost_micros' => 0];
        foreach ($visible as $w) {
            $stages = $byWorkspace[$w->id] ?? $empty;
            $c = $costs[$w->id];
            foreach ($totalCosts as $k => $_) {
                $totalCosts[$k] += $c[$k];
            }
            $out['brands'][] = ['workspace_id' => $w->id, 'name' => $w->name, 'stages' => $stages, 'rates' => self::rates($stages), 'message_costs' => $c];
        }
        $out['totals'] = ['stages' => $funnel['stages'], 'rates' => self::rates($funnel['stages']), 'message_costs' => $totalCosts];

        return $out;
    }

    /**
     * One row per brand and a total, for CSV.
     *
     * @param  array<string, mixed>  $report
     * @return list<array<string, int|float|string|null>>
     */
    public static function rows(array $report): array
    {
        $row = fn (string $id, string $name, array $b): array => [
            'workspace_id' => $id, 'name' => $name, ...$b['stages'],
            'confirmation_rate' => $b['rates']['confirmed'], 'delivery_rate' => $b['rates']['delivered'], 'refusal_rate' => $b['rates']['refused'],
            'messages' => $b['message_costs']['messages'], 'billable_messages' => $b['message_costs']['billable'],
            'message_cost_usd' => number_format($b['message_costs']['cost_micros'] / 1_000_000, 6, '.', ''),
        ];
        $rows = [];
        foreach ($report['brands'] as $b) {
            $rows[] = $row($b['workspace_id'], $b['name'], $b);
        }
        $rows[] = $row('all', 'all', $report['totals']);

        return $rows;
    }

    /**
     * @param  array<string, int>  $s
     * @return array{contacted: float|null, confirmed: float|null, delivered: float|null, refused: float|null}
     */
    private static function rates(array $s): array
    {
        $rate = fn (int $a, int $b): ?float => $b > 0 ? round($a / $b, 4) : null;

        return [
            'contacted' => $rate($s['contacted'], $s['placed']),
            'confirmed' => $rate($s['confirmed'], $s['confirmed'] + $s['cancelled']),
            'delivered' => $rate($s['delivered'], $s['shipped']),
            'refused' => $rate($s['refused'], $s['delivered'] + $s['refused']),
        ];
    }
}
