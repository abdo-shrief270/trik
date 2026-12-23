<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Billing\BillingGate;
use App\Support\Cache\Generational;
use App\Support\Features\Features;
use App\Support\Limits\Limit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\Access;
use Modules\Billing\Domain\SubscriptionStatus;
use Throwable;

/**
 * What billing allows a workspace (App\Support\Billing\BillingGate): read before every campaign send, so the
 * subscription's state (not the verdict: a trial ends without any write) is cached for a minute under a generation
 * (Generational, like suspension and limits). Every write to a subscription calls invalidate() in its transaction.
 * Only where the `billing` feature is on; a workspace without a subscription yet is not limited. Also the plan's daily
 * broadcast limit (from the subscription's copy of its plan's terms; after a cancellation or an expiry, the lower of
 * that and the default).
 * Reads the workspace's shard, inside the workspace. Stateless (Octane).
 */
final class AccessCache implements BillingGate
{
    // v4: the entry also carries the bundle, the current period and the overage setting (#147; a new name: entries cached
    // by the previous release aren't read). Every write to the subscription bumps both names.
    private const string NAME = 'billing-access-v4';

    private const string PREVIOUS_NAME = 'billing-access-v3';

    private const int TTL = 60;

    public function restriction(string $workspaceId): ?string
    {
        if (! Features::enabled('billing', $workspaceId)) {
            return null;
        }
        $state = $this->state($workspaceId);
        if ($state['status'] === null) {
            return null;
        }

        return Access::restriction(SubscriptionStatus::from($state['status']),
            $state['trial_ends_at'] !== null ? CarbonImmutable::parse($state['trial_ends_at']) : null,
            $state['past_due_since'] !== null ? CarbonImmutable::parse($state['past_due_since']) : null,
            (int) config('billing.dunning.grace_days', 7), CarbonImmutable::now());
    }

    public function planBroadcastLimit(string $workspaceId): ?array
    {
        if (! Features::enabled('billing', $workspaceId)) {
            return null;
        }
        $state = $this->state($workspaceId);
        if ($state['status'] === null || $state['plan'] === null || $state['daily_broadcast_limit'] === null) {
            return null;
        }
        if (SubscriptionStatus::from($state['status'])->isRunning()) {
            return ['plan' => $state['plan'], 'limit' => $state['daily_broadcast_limit']];
        }

        // cancelled or expired: the campaigns already scheduled or sending in parts keep the lower of the default and
        // the last terms' limit (a Starter workspace whose plan ended doesn't jump to the default's 50,000)
        return ['plan' => $state['plan'], 'limit' => min(Limit::BroadcastDailyCap->default(), $state['daily_broadcast_limit'])];
    }

    public function planNumbers(string $workspaceId): ?array
    {
        if (! Features::enabled('billing', $workspaceId)) {
            return null;
        }
        $state = $this->state($workspaceId);
        $running = $state['status'] !== null && SubscriptionStatus::from($state['status'])->isRunning();
        if (! $running || $state['plan'] === null || $state['numbers'] === null) {
            return null;
        }

        return ['plan' => $state['plan'], 'limit' => $state['numbers']];
    }

    public function confirmationBlocked(string $workspaceId, string $orderId): bool
    {
        if (! $this->capMayApply($workspaceId)) {
            return false;
        }

        // the cached state says the setting may stop this order: decide on the row itself, one order at a time (#590
        // follow-up). The subscription row is locked for the decision (then the meter: the cycle's lock order). One
        // statement counts the order on the meter and counts the orders before it (UsageMeter::recordAndCountBefore:
        // those let through, those not sent for confirmation, and the undecided ones that entered Trik before it); a
        // second writes the decision (`gate`) under the same lock. So two orders at the boundary can't both take the
        // last extra order (never over the cap), and can't both be held back while the cap still has room. Held-back
        // orders don't count: they don't use the room, and they are not billed (UsageMeter::billable).
        /** @var bool|null $blocked */
        $blocked = app(TenantContext::class)->run($workspaceId, fn (): ?bool => DB::transaction(function () use ($workspaceId, $orderId): ?bool {
            $row = DB::table('billing_subscriptions')->where('workspace_id', $workspaceId)->lockForUpdate()
                ->first(['status', 'plan', 'terms', 'period_start', 'period_end', 'overage_mode', 'overage_cap', 'overage_carry']);
            if ($row === null || ! in_array((string) $row->status, [SubscriptionStatus::Active->value, SubscriptionStatus::PastDue->value], true)
                || $row->overage_mode === 'allow' || $row->period_start === null || $row->period_end === null) {
                return null;
            }
            $from = CarbonImmutable::parse((string) $row->period_start);
            $cap = $row->overage_mode === 'cap' ? max(0, (int) $row->overage_cap) : 0;
            $meter = app(UsageMeter::class);
            $used = $meter->recordAndCountBefore($orderId, $from, CarbonImmutable::parse((string) $row->period_end));
            $included = app(Plans::class)->fromRow((string) $row->plan, $row->terms)->includedOrders;

            // past what the setting lets through, counting what a change during the period already let through (#147)
            $blocked = Invoices::overageReached($used, $included, $cap, Subscriptions::carryOf($row->overage_carry, $from));
            $meter->decide($orderId, $blocked);

            return $blocked;
        }));
        if ($blocked === null) {
            return false;
        }
        // committed: the listener after the engine's needs no statement for this order
        app(DecidedOrders::class)->add($orderId);

        return $blocked;
    }

    /**
     * A new order the confirmation engine didn't send for confirmation (UsageListener, after the engine's own listener):
     * with cap or block in a paid term, it is marked on the meter so the overage decisions count it whenever it entered
     * (#147 polish: the cap is exact). Nothing with allow or in the trial (one cached state read), and no statement for
     * an order whose decision was just written in this dispatch (DecidedOrders: it was sent, or held back, never unsent).
     */
    public function confirmationNotSent(string $workspaceId, string $orderId): void
    {
        if (app(DecidedOrders::class)->pull($orderId)) {
            return;
        }
        if ($this->capMayApply($workspaceId)) {
            app(TenantContext::class)->run($workspaceId, fn () => app(UsageMeter::class)->markUnsent($orderId));
        }
    }

    /** Billing is on and the cached state is a paid term (active, past due) with cap or block in a known period. */
    private function capMayApply(string $workspaceId): bool
    {
        if (! Features::enabled('billing', $workspaceId)) {
            return false;
        }
        $state = $this->state($workspaceId);
        $running = $state['status'] !== null && in_array(SubscriptionStatus::from($state['status']), [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true);

        return $running && $state['overage_mode'] !== 'allow' && $state['period_start'] !== null && $state['period_end'] !== null;
    }

    /** @return array{status: string|null, trial_ends_at: string|null, past_due_since: string|null, plan: string|null, daily_broadcast_limit: int|null, numbers: int|null, included_orders: int|null, period_start: string|null, period_end: string|null, overage_mode: string, overage_cap: int|null, overage_carry?: array{used: int, billed: int}|null} */
    public function state(string $workspaceId): array
    {
        /** @var array{status: string|null, trial_ends_at: string|null, past_due_since: string|null, plan: string|null, daily_broadcast_limit: int|null, numbers: int|null, included_orders: int|null, period_start: string|null, period_end: string|null, overage_mode: string, overage_cap: int|null, overage_carry?: array{used: int, billed: int}|null} */
        return Generational::remember(self::NAME, $workspaceId, self::TTL, function () use ($workspaceId): array {
            // inside the workspace whatever the caller's context: its shard, and the row-level security that shows its row
            $row = app(TenantContext::class)->run($workspaceId, fn (): ?object => DB::table('billing_subscriptions')
                ->where('workspace_id', $workspaceId)->first(['status', 'trial_ends_at', 'past_due_since', 'plan', 'terms', 'period_start', 'period_end', 'overage_mode', 'overage_cap', 'overage_carry']));
            // the plan's terms as the subscription took them (a price or limit change in HQ waits for its renewal)
            $plan = $row !== null ? app(Plans::class)->fromRow((string) $row->plan, $row->terms) : null;

            return [
                'plan' => $plan?->key,
                'daily_broadcast_limit' => $plan?->dailyBroadcastLimit,
                'numbers' => $plan?->numbers,
                'included_orders' => $plan?->includedOrders,
                'period_start' => $row?->period_start !== null ? CarbonImmutable::parse((string) $row->period_start)->toIso8601String() : null,
                'period_end' => $row?->period_end !== null ? CarbonImmutable::parse((string) $row->period_end)->toIso8601String() : null,
                'overage_mode' => $row !== null && is_string($row->overage_mode) ? $row->overage_mode : 'allow',
                'overage_cap' => $row?->overage_cap !== null ? (int) $row->overage_cap : null,
                'overage_carry' => $row !== null ? Subscriptions::carryOf($row->overage_carry, $row->period_start !== null ? CarbonImmutable::parse((string) $row->period_start) : null) : null,
                'status' => $row !== null ? (string) $row->status : null,
                'trial_ends_at' => $row?->trial_ends_at !== null ? CarbonImmutable::parse((string) $row->trial_ends_at)->toIso8601String() : null,
                'past_due_since' => $row?->past_due_since !== null ? CarbonImmutable::parse((string) $row->past_due_since)->toIso8601String() : null,
            ];
        });
    }

    /**
     * Call in the transaction that writes the subscription (on the workspace's shard): a new generation now (Redis
     * down: the write rolls back) and again once that transaction commits.
     */
    public static function invalidate(string $workspaceId): void
    {
        // the plan decides features sold by plan (feature flags v2): their cached state follows the subscription
        Features::invalidatePlan($workspaceId);
        Generational::bump(self::NAME, $workspaceId);
        Generational::bump(self::PREVIOUS_NAME, $workspaceId);
        DB::afterCommit(static function () use ($workspaceId): void {
            try {
                Generational::bump(self::NAME, $workspaceId);
                Generational::bump(self::PREVIOUS_NAME, $workspaceId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
