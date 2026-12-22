<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Workspaces\Application\AuditLog;
use Throwable;

/**
 * Unpaid subscriptions follow the country rule (owner decision 2026-12-21). #591's backfill pinned every existing
 * subscription to the currency it was billed in then (source `previous`); an unpaid one that isn't locked (a trial, or
 * a trial that ended or was cancelled without a payment) now follows its workspace's country like a new one: the pin is
 * removed, and a trial without a chosen plan takes its trial terms in the country's currency (where the trial plan is
 * sold in it). Locked (paid) subscriptions and the ones with a paid invoice are untouched; Trik HQ's override still wins.
 * Each move is audited in the workspace's log (`billing.currency_changed`, `reason` `country_rule`).
 *
 * Ids are read on an owner connection in batches (keyset, by workspace id); each workspace is moved inside itself, under
 * its row lock, in its own short transaction, re-checking the row. Re-runnable: a moved row has no pin left. Run by the
 * migration on each database (2026_12_31_000610) and by `billing:currency-follow-country`.
 */
final class CountryRuleBackfill
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Plans $plans,
        private readonly Subscriptions $subscriptions,
        private readonly BillingCurrencies $currencies,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{moved: int, failed: int} */
    public function run(string $ownerConnection, int $batch = 500): array
    {
        $after = '00000000-0000-0000-0000-000000000000';
        $totals = ['moved' => 0, 'failed' => 0];
        do {
            $ids = DB::connection($ownerConnection)->table('billing_subscriptions')
                ->whereNotNull('billing_currency')->whereNull('billing_currency_locked_at')
                ->whereNotIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::PastDue->value])
                ->where('workspace_id', '>', $after)->orderBy('workspace_id')->limit(max(1, $batch))->pluck('workspace_id')->all();
            foreach ($ids as $id) {
                $after = (string) $id;
                try {
                    $totals['moved'] += $this->move($after) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                    $totals['failed']++;
                }
            }
        } while (count($ids) === max(1, $batch));

        return $totals;
    }

    /** Moves one workspace's unpaid subscription to the country rule; false when there is nothing to move. */
    public function move(string $workspaceId): bool
    {
        return $this->tenant->run($workspaceId, fn (): bool => DB::transaction(function () use ($workspaceId): bool {
            $sub = Subscription::query()->lockForUpdate()->first();
            if ($sub === null || $sub->billing_currency === null || $sub->billing_currency_locked_at !== null
                || in_array($sub->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
                || Invoice::query()->where('status', InvoiceStatus::Paid)->exists()) {
                return false;
            }
            $before = $this->currencies->describeSubscription($sub);
            $sub->forceFill(['billing_currency' => null, 'billing_currency_country' => null]);
            $after = $this->currencies->describeSubscription($sub);
            $from = Plans::subscriptionCurrency($sub);
            if ($sub->status === SubscriptionStatus::Trialing && $sub->plan_chosen_at === null && $from !== $after['currency']) {
                // the trial's own terms in the new currency (nothing is invoiced during a trial); kept when not sold in it
                $this->plans->snapshot($sub, $sub->plan, $after['currency']);
            }
            $this->subscriptions->save($sub);
            $this->audit->workspace($workspaceId, 'billing.currency_changed', null, data: [
                'reason' => 'country_rule', 'country' => $after['country'],
                'currency' => ['from' => $before['currency'], 'to' => $after['currency']],
                'source' => ['from' => $before['source'], 'to' => $after['source']],
                'subscription_currency' => ['from' => $from, 'to' => Plans::subscriptionCurrency($sub)],
            ]);

            return true;
        }));
    }
}
