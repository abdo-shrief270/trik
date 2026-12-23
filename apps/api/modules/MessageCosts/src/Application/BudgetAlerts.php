<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\MessageCosts\Domain\BudgetLevels;
use Modules\MessageCosts\Infrastructure\Models\Budget;
use Modules\MessageCosts\Infrastructure\Models\BudgetAlert;
use Modules\MessageCosts\Infrastructure\Notifications\BudgetAlertNotice;
use Modules\Workspaces\Application\MailRecipients;
use Throwable;

/**
 * Raises the budget alerts reached this month (#136), once each: under the budget row's lock it compares the month's
 * spend with the budget and each category cap, records the highest level reached per scope (`message_costs_alerts`,
 * unique per month, scope and level; `alerted` on the budget), and after commit pushes `message_costs.budget_alert`
 * on `inbox:{workspace}` (scope and level, no amounts) and emails the owners and admins (queued). Skipping a level
 * (40% to 85% in one batch) sends the higher one only. Inside the workspace.
 */
final class BudgetAlerts
{
    public function __construct(private readonly MonthSpend $spend, private readonly Realtime $realtime, private readonly MailRecipients $recipients) {}

    /** @return list<array{scope: string, level: int, spent: int, limit: int}> the alerts raised */
    public function check(string $workspaceId): array
    {
        $state = null;
        $raised = DB::transaction(function () use ($workspaceId, &$state): array {
            $budget = Budget::query()->lockForUpdate()->find($workspaceId);
            if ($budget === null) {
                return [];
            }
            $spend = $this->spend->of($workspaceId);
            $alerted = BudgetLevels::alertedIn($spend['month'], $budget->alerted);
            $crossed = BudgetLevels::crossed($budget->monthly_micros, Budgets::caps($budget), $spend['total'], $spend['by_category'], $alerted);
            if ($crossed === []) {
                return [];
            }

            $raised = [];
            foreach ($crossed as $c) {
                $inserted = BudgetAlert::query()->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'month' => $spend['start']->toDateString(),
                    'scope' => $c['scope'], 'level' => $c['level'], 'spent_micros' => $c['spent'], 'limit_micros' => $c['limit'], 'created_at' => now(),
                ]);
                $alerted[$c['scope']] = $c['level'];
                if ($inserted > 0) {
                    $raised[] = $c;
                }
            }
            $budget->alerted = ['month' => $spend['month'], ...$alerted];
            $budget->save();
            $state = ['by_category' => $spend['by_category'], 'hard_stop' => $budget->hard_stop_marketing, 'start' => $spend['start']];

            return $raised;
        });

        if ($raised !== [] && $state !== null) {
            $this->notify($workspaceId, $raised, $state);
        }

        return $raised;
    }

    /**
     * @param  list<array{scope: string, level: int, spent: int, limit: int}>  $raised
     * @param  array{by_category: array<string, int>, hard_stop: bool, start: CarbonImmutable}  $state  the month, for the email
     */
    private function notify(string $workspaceId, array $raised, array $state): void
    {
        try {
            $this->realtime->publish(array_map(fn (array $c): array => ['channel' => 'inbox:'.$workspaceId,
                'data' => ['type' => 'message_costs.budget_alert', 'scope' => $c['scope'], 'level' => $c['level']]], $raised));
        } catch (Throwable $e) {
            report($e);
        }

        $name = (string) Catalog::table('workspaces')->where('id', $workspaceId)->value('name');
        $emails = Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $workspaceId)->whereIn('m.role', ['owner', 'admin'])->pluck('u.email')->all();
        $url = rtrim((string) config('app.frontend_url'), '/').'/settings/message-costs';
        $daysLeft = $state['start']->daysInMonth - (int) CarbonImmutable::now($state['start']->getTimezone())->day;
        foreach ($this->recipients->of($workspaceId, $emails) as $to) {
            foreach ($raised as $c) {
                $notice = new BudgetAlertNotice($name, $c['scope'], $c['level'], $c['spent'], $c['limit'], $url);
                $notice->byCategory = $state['by_category'];
                $notice->hardStop = $state['hard_stop'];
                $notice->month = $state['start']->toDateString();
                $notice->daysLeft = $daysLeft;
                Notification::route('mail', $to->email)->notify($notice->to($to->name, $to->locale));
            }
        }
    }
}
