<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Orders\Application\OrderReports;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\WorkspaceLocale;
use stdClass;

/**
 * Targets and commission (#279), per agent and calendar month in the workspace's time zone. Results come from the
 * order history: confirmed orders are those the agent moved to confirmed in the month (as the agent performance
 * report counts them); delivered orders are those delivered in the month that the agent confirmed (the latest
 * confirmation by a person). Commission = delivered orders × `commission_per_delivered` + delivered value ×
 * `commission_rate_bp` / 10,000, in piastres, rounded down. Targets are optional per measure (null: none).
 * Everyone's rows are for `team.commission.view_all` only (VIEW_ALL); every other reader gets their own.
 */
final class Targets
{
    /**
     * Seeing every agent's targets and commission (owners, admins, supervisors). Without it, `GET /team/targets` gives
     * only the caller's own row, like `/team/me/targets` (owner decision 2026-12-18, #582).
     */
    public const string VIEW_ALL = 'team.commission.view_all';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TeamPeople $people,
        private readonly OrderReports $orders,
        private readonly WorkspaceLocale $locale,
        private readonly UserLookup $users,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array{confirmed_orders?: int|null, delivered_orders?: int|null, delivered_value?: int|null, commission_per_delivered?: int, commission_rate_bp?: int}  $data
     * @return array<string, mixed>
     */
    public function set(string $userId, string $month, array $data, string $actorId): array
    {
        $this->people->assertAgent($userId, 'user_id');
        $ws = $this->tenant->require();
        $day = $month.'-01';
        $now = now();
        $row = ['confirmed_orders' => null, 'delivered_orders' => null, 'delivered_value' => null, 'commission_per_delivered' => 0, 'commission_rate_bp' => 0];
        $current = DB::table('team_targets')->where('workspace_id', $ws)->where('user_id', $userId)->where('month', $day)->first();
        if ($current !== null) {
            foreach (array_keys($row) as $k) {
                $row[$k] = $current->{$k};
            }
        }
        $row = [...$row, ...array_intersect_key($data, $row)];
        DB::table('team_targets')->upsert(
            [['id' => $current->id ?? (string) Str::uuid7(), 'workspace_id' => $ws, 'user_id' => $userId, 'month' => $day, ...$row, 'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]],
            ['workspace_id', 'user_id', 'month'],
            [...array_keys($row), 'updated_by', 'updated_at'],
        );
        $this->audit->workspace($ws, 'team.target_set', $actorId, $userId, ['month' => $month, ...$row]);

        return $this->report($month, $userId)[0];
    }

    /**
     * Each agent's target and results for the month (`$only`: one agent), with progress and commission.
     *
     * @return list<array<string, mixed>>
     */
    public function report(string $month, ?string $only = null): array
    {
        $ws = $this->tenant->require();
        ['timezone' => $tz, 'currency' => $currency] = $this->locale->get($ws);
        $from = CarbonImmutable::parse($month.'-01', $tz)->startOfMonth();
        $to = $from->addMonth();
        $confirmed = $this->orders->confirmationsByActor($from->utc(), $to->utc(), $currency);
        $delivered = $this->orders->deliveriesByConfirmer($from->utc(), $to->utc(), $currency);
        $targets = DB::table('team_targets')->where('workspace_id', $ws)->where('month', $from->toDateString())
            ->when($only !== null, fn ($q) => $q->where('user_id', $only))->get()->keyBy('user_id');
        $ids = $only !== null ? [$only] : array_values(array_unique(array_map('strval', [...array_keys($confirmed), ...array_keys($delivered), ...$targets->keys()->all()])));
        $people = $this->users->find($ids);

        $rows = array_map(function (string $id) use ($confirmed, $delivered, $targets, $people, $month, $currency): array {
            /** @var stdClass|null $t */
            $t = $targets->get($id);
            $done = ['confirmed_orders' => $confirmed[$id]['confirmations'] ?? 0, 'confirmed_value' => $confirmed[$id]['revenue_minor'] ?? 0,
                'delivered_orders' => $delivered[$id]['delivered'] ?? 0, 'delivered_value' => $delivered[$id]['delivered_minor'] ?? 0];
            $goal = ['confirmed_orders' => $t?->confirmed_orders, 'delivered_orders' => $t?->delivered_orders, 'delivered_value' => $t?->delivered_value];
            $perDelivered = (int) ($t->commission_per_delivered ?? 0);
            $rate = (int) ($t->commission_rate_bp ?? 0);

            return [
                'user_id' => $id,
                'name' => $people[$id]['name'] ?? null,
                'month' => $month,
                'currency' => $currency,
                'results' => $done,
                'targets' => array_map(fn (mixed $v): ?int => $v === null ? null : (int) $v, $goal),
                'progress' => array_map(fn (string $k): ?float => $goal[$k] === null || (int) $goal[$k] === 0 ? null : round($done[$k] / (int) $goal[$k], 3), array_combine(array_keys($goal), array_keys($goal))),
                'commission' => ['per_delivered' => $perDelivered, 'rate_bp' => $rate, 'amount' => $done['delivered_orders'] * $perDelivered + intdiv($done['delivered_value'] * $rate, 10_000)],
            ];
        }, $ids);
        usort($rows, fn (array $a, array $b): int => [$b['results']['delivered_orders'], $b['results']['confirmed_orders'], $a['user_id']] <=> [$a['results']['delivered_orders'], $a['results']['confirmed_orders'], $b['user_id']]);

        return $rows;
    }

    /**
     * A report() row without what the agent achieved: results, progress and the commission amount are null; the targets
     * and the commission settings (what the caller just set) stay. For someone who may set targets but not see other
     * agents' results (#588 follow-up).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function withoutResults(array $row): array
    {
        $commission = is_array($row['commission'] ?? null) ? $row['commission'] : [];

        return [...$row, 'results' => null, 'progress' => null, 'commission' => [...$commission, 'amount' => null]];
    }

    public static function month(?string $value, string $timezone): string
    {
        if ($value === null) {
            return now($timezone)->format('Y-m');
        }
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $value) !== 1) {
            throw Problem::invalid(['month' => ['A month as YYYY-MM.']]);
        }

        return $value;
    }
}
