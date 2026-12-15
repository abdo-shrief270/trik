<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use Carbon\CarbonImmutable;
use Modules\Inbox\Application\ConversationRouting;
use Modules\MessageCosts\Application\CostReport;
use Modules\Orders\Application\OrderReports;
use Modules\Team\Application\ResponseTargets;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The owner dashboard (#140): today, the last 7 and the last 30 days (the workspace's days): cash-on-delivery orders by
 * where they are now, the confirmation and refusal rates, revenue confirmed and delivered (in the workspace's
 * currency), conversations started and answered, targets missed, message costs; and the inbox now. About a dozen
 * small queries: the orders in one scan of the 30 days, the rest from indexes and counters.
 */
final class Dashboard
{
    public const array PERIODS = ['today' => 0, '7d' => 6, '30d' => 29];

    public function __construct(
        private readonly WorkspaceLocale $locale,
        private readonly OrderReports $orders,
        private readonly ConversationRouting $conversations,
        private readonly ResponseTargets $targets,
        private readonly CostReport $costs,
    ) {}

    /** @return array<string, mixed> the `AnalyticsDashboard` shape */
    public function build(string $workspaceId, ?string $source = null): array
    {
        ['timezone' => $tz, 'currency' => $currency] = $this->locale->get($workspaceId);
        $today = CarbonImmutable::now($tz)->startOfDay();
        $ranges = [];
        foreach (self::PERIODS as $key => $back) {
            $ranges[$key] = ReportRange::of($today->subDays($back)->toDateString(), $today->toDateString(), $tz);
        }
        $orders = $this->orders->periods(array_map(fn (ReportRange $r): array => [$r->fromUtc, $r->toUtc], $ranges), $currency, $source);

        $periods = [];
        foreach ($ranges as $key => $r) {
            $o = $orders[$key]['orders'];
            $decided = $o['confirmed'] + $o['cancelled'];
            $doors = $o['delivered'] + $o['refused'];
            $periods[] = [
                'key' => $key,
                'from' => $r->fromDay,
                'to' => $r->toDay,
                'orders' => $o,
                'confirmation_rate' => $decided > 0 ? round($o['confirmed'] / $decided, 4) : null,
                'refusal_rate' => $doors > 0 ? round($o['refused'] / $doors, 4) : null,
                'revenue' => ['currency' => $currency, ...$orders[$key]['revenue']],
                'conversations' => [...$this->conversations->periodStats($r->fromUtc, $r->toUtc), 'targets_missed' => $this->targets->breaches($r->fromUtc, $r->toUtc->subMicrosecond())],
                'message_costs' => $this->costs->total($workspaceId, $r->fromDay, $r->toDay),
            ];
        }

        return [
            'timezone' => $tz,
            'generated_at' => now()->toIso8601String(),
            'source' => $source,
            'now' => $this->conversations->nowCounts(),
            'periods' => $periods,
        ];
    }
}
