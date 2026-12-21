<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Sharding\Catalog;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Orders\Application\OrderReports;
use Modules\Team\Application\ResponseTargets;
use Modules\WhatsApp\Application\AgentMessages;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Agent performance (#143) in a period: per person, customers written to and messages sent (WhatsApp, not automatic),
 * first replies and the median time to them and conversations closed (Inbox, by the conversation's assignee), waits
 * past their target (Team), orders moved to confirmed and their totals (Orders). Satisfaction isn't measured yet.
 * `$only` limits the rows to one person (agents see their own row). `$revenueOf` (#588 follow-up, the commission
 * decision of 2026-12-18): confirmed revenue is everyone's for `team.commission.view_all` (null here: owners, admins,
 * supervisors); for anyone else (read-only, a custom role) only their own row keeps it, the others say null. Five
 * queries, plus the names.
 */
final class AgentPerformance
{
    public function __construct(
        private readonly WorkspaceLocale $locale,
        private readonly AgentMessages $messages,
        private readonly ConversationRouting $conversations,
        private readonly ResponseTargets $targets,
        private readonly OrderReports $orders,
    ) {}

    /** @return list<array<string, mixed>> the `AgentPerformance` rows, busiest first */
    public function rows(string $workspaceId, ReportRange $range, ?string $only = null, ?string $revenueOf = null): array
    {
        $currency = $this->locale->get($workspaceId)['currency'];
        $sent = $this->messages->byAgent($range->fromUtc, $range->toUtc);
        $conversations = $this->conversations->agentStats($range->fromUtc, $range->toUtc);
        $breaches = $this->targets->breachesByAssignee($range->fromUtc, $range->toUtc);
        $confirmed = $this->orders->confirmationsByActor($range->fromUtc, $range->toUtc, $currency);

        $ids = $only !== null ? [$only] : array_values(array_unique([...array_keys($sent), ...array_keys($conversations), ...array_keys($breaches), ...array_keys($confirmed)]));
        $names = $ids === [] ? [] : Catalog::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();

        $rows = [];
        foreach ($ids as $id) {
            $c = $conversations[$id] ?? [];
            $rows[] = [
                'user_id' => $id,
                'name' => isset($names[$id]) ? (string) $names[$id] : null,
                'conversations_handled' => $sent[$id]['customers'] ?? 0,
                'messages_sent' => $sent[$id]['messages'] ?? 0,
                'first_responses' => $c['first_responses'] ?? 0,
                'first_response_median_seconds' => $c['first_response_median_seconds'] ?? null,
                'resolved' => $c['resolved'] ?? 0,
                'resolution_median_seconds' => $c['resolution_median_seconds'] ?? null,
                'targets_missed' => $breaches[$id] ?? 0,
                'confirmations' => $confirmed[$id]['confirmations'] ?? 0,
                'confirmed_revenue_minor' => $revenueOf === null || $revenueOf === $id ? ($confirmed[$id]['revenue_minor'] ?? 0) : null,
                'satisfaction' => null,
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$b['conversations_handled'], $b['confirmations'], $a['user_id']] <=> [$a['conversations_handled'], $a['confirmations'], $b['user_id']]);

        return $rows;
    }
}
