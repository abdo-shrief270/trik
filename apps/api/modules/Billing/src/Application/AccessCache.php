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
    // v3: the entry carries the plan, its daily broadcast limit and its numbers (a new name: entries cached by the previous
    // release aren't read)
    private const string NAME = 'billing-access-v3';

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

    /** @return array{status: string|null, trial_ends_at: string|null, past_due_since: string|null, plan: string|null, daily_broadcast_limit: int|null, numbers: int|null} */
    public function state(string $workspaceId): array
    {
        /** @var array{status: string|null, trial_ends_at: string|null, past_due_since: string|null, plan: string|null, daily_broadcast_limit: int|null, numbers: int|null} */
        return Generational::remember(self::NAME, $workspaceId, self::TTL, function () use ($workspaceId): array {
            // inside the workspace whatever the caller's context: its shard, and the row-level security that shows its row
            $row = app(TenantContext::class)->run($workspaceId, fn (): ?object => DB::table('billing_subscriptions')
                ->where('workspace_id', $workspaceId)->first(['status', 'trial_ends_at', 'past_due_since', 'plan', 'terms']));
            // the plan's terms as the subscription took them (a price or limit change in HQ waits for its renewal)
            $plan = $row !== null ? app(Plans::class)->fromRow((string) $row->plan, $row->terms) : null;

            return [
                'plan' => $plan?->key,
                'daily_broadcast_limit' => $plan?->dailyBroadcastLimit,
                'numbers' => $plan?->numbers,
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
        Generational::bump(self::NAME, $workspaceId);
        DB::afterCommit(static function () use ($workspaceId): void {
            try {
                Generational::bump(self::NAME, $workspaceId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
