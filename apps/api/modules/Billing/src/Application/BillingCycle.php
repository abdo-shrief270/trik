<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\Jobs\ChargeInvoice;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Orders\Application\OrderReports;
use Modules\Workspaces\Application\AuditLog;

/**
 * The billing cycle for one workspace (CycleCommand runs it hourly inside each workspace where `billing` is on).
 * Safe to run any number of times: every step is keyed by the period it closes (invoice idempotency keys, the
 * subscription's own dates), under the subscription's row lock.
 *
 * 1. **Trial:** reminder emails `billing.trial.reminder_days` before the end; at the end, a chosen plan starts its
 *    first term (an invoice charged to a saved method, else due at a checkout: past_due from then); no plan: `expired`
 *    (limited: a banner and no new campaigns, orders keep being confirmed). Orders during the trial are free.
 * 2. **Each month** (period end): the meter is reconciled, orders past the bundle are billed (in arrears, at the terms
 *    the month ran under); at a term's end the next term's price is billed (in advance, at the plan's terms as they are
 *    then: HQ price changes apply from renewals) with them and a pending downgrade applies, or a cancellation
 *    ends the subscription (`cancelled`). Months the cycle missed are caught up, one invoice each.
 *    Currency (#147): a term is priced in the workspace's billing currency as it is when the term begins; when a
 *    renewal changes the currency, the month that ended is billed on its own overage invoice in the old one. Orders
 *    past the bundle are billed up to the subscription's overage setting (allow, cap at N, block: none). A pending
 *    downgrade to a plan not sold in the billing currency is not applied: the term renews on the current plan, the
 *    reason is kept (`renewal_note`), audited (`billing.pending_change_kept`) and emailed to the owners.
 * 3. **Dunning:** past_due retries the saved method after `billing.dunning.retry_days`; after `grace_days` the workspace
 *    is limited; after `cancel_after_days` the subscription is cancelled.
 * Charges run in ChargeInvoice jobs (never inside the lock); emails are queued after commit.
 */
final class BillingCycle
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Subscriptions $subscriptions,
        private readonly Invoices $invoices,
        private readonly UsageMeter $meter,
        private readonly Plans $plans,
        private readonly BillingNotifier $notifier,
        private readonly DataExports $exports,
        private readonly AuditLog $audit,
        private readonly OrderReports $orders,
    ) {}

    /** @return array{invoices: int, charges: int, notices: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $this->subscriptions->ensure();
        $notices = [];
        $charges = [];
        $issued = 0;

        DB::transaction(function () use ($now, &$notices, &$charges, &$issued): void {
            $sub = $this->subscriptions->lock();
            $hasMethod = PaymentMethod::query()->exists();
            $collect = function (?Invoice $invoice) use ($sub, $hasMethod, $now, &$notices, &$charges, &$issued): void {
                if ($invoice === null || ! $invoice->wasRecentlyCreated) {
                    return;
                }
                $issued++;
                if ($invoice->status !== InvoiceStatus::Open) {
                    return;
                }
                if ($hasMethod) {
                    $charges[] = $invoice->id;
                } else {
                    $notices[] = ['invoice_due', $this->invoices->forMail($invoice)];
                    if ($sub->status === SubscriptionStatus::Active) {
                        $this->subscriptions->pastDue($sub, $now);
                    }
                }
            };

            if ($sub->status === SubscriptionStatus::Trialing) {
                $this->trial($sub, $now, $notices, $collect);
            }
            for ($i = 0; $i < 36 && in_array($sub->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true) && CarbonImmutable::parse($sub->period_end)->lessThanOrEqualTo($now); $i++) {
                $this->closePeriod($sub, $collect, $notices);
            }
            if ($sub->status === SubscriptionStatus::PastDue) {
                $this->dunning($sub, $now, $hasMethod, $charges);
            }
            $this->subscriptions->save($sub);
        });

        foreach (array_unique($charges) as $invoiceId) {
            ChargeInvoice::dispatch($invoiceId);
        }
        $workspaceId = $this->tenant->require();
        foreach ($notices as [$kind, $data]) {
            $this->notifier->tell($workspaceId, $kind, $data);
        }
        $this->exports->expire();

        return ['invoices' => $issued, 'charges' => count(array_unique($charges)), 'notices' => count($notices)];
    }

    /**
     * @param  list<array{0: 'trial_ending'|'trial_ended'|'invoice_due'|'plan_change_kept', 1: array<string, string|int>}>  $notices
     * @param  callable(?Invoice): void  $collect
     */
    private function trial(Subscription $sub, CarbonImmutable $now, array &$notices, callable $collect): void
    {
        $ends = CarbonImmutable::parse($sub->trial_ends_at ?? $sub->period_end);
        if ($ends->greaterThan($now)) {
            $days = array_values(array_unique(array_map('intval', (array) config('billing.trial.reminder_days', []))));
            rsort($days);
            for ($idx = count($days) - 1; $idx >= $sub->trial_reminders_sent; $idx--) {
                if ($now->greaterThanOrEqualTo($ends->subDays($days[$idx]))) {
                    $sub->trial_reminders_sent = $idx + 1;
                    $notices[] = ['trial_ending', ['days' => max(1, (int) ceil($now->diffInSeconds($ends, true) / 86400)), 'ends' => $ends->toIso8601String(),
                        'confirmed' => $this->orders->periods(['trial' => [CarbonImmutable::parse($sub->period_start), $now]], Plans::subscriptionCurrency($sub))['trial']['orders']['confirmed']]];
                    break;
                }
            }

            return;
        }

        if ($sub->cancel_at_period_end) {
            $sub->forceFill(['status' => SubscriptionStatus::Cancelled, 'ended_at' => $ends, 'cancel_at_period_end' => false]);
            $notices[] = ['trial_ended', []];

            return;
        }
        if ($sub->plan_chosen_at === null) {
            $sub->forceFill(['status' => SubscriptionStatus::Expired, 'ended_at' => $ends]);
            $notices[] = ['trial_ended', []];

            return;
        }

        // the chosen plan's first term starts where the trial ended; an unpaid "pay now" invoice is replaced by it
        $this->invoices->voidOpen(InvoiceKind::Start, $sub, $sub->pending_plan ?? $sub->plan);
        $interval = $sub->pending_interval ?? $sub->interval;
        $termEnd = $ends->addMonthsNoOverflow($interval === Interval::Year ? 12 : 1);
        // a new subscription's first term: the plan's terms as they are now, in the workspace's billing currency
        $plan = $this->plans->snapshot($sub, $sub->pending_plan ?? $sub->plan, $this->plans->billingCurrency($sub->workspace_id));
        $sub->forceFill([
            'status' => SubscriptionStatus::Active, 'interval' => $interval, 'pending_plan' => null, 'pending_interval' => null,
            'anchor_at' => $ends, 'cycle' => 0, 'period_start' => $ends, 'period_end' => $ends->addMonthNoOverflow(), 'term_ends_at' => $termEnd,
        ]);
        $collect($this->invoices->issue($sub, $sub->plan, $interval, InvoiceKind::Subscription,
            [$this->invoices->planLine($plan, $interval, $ends, $termEnd)], $ends, $termEnd, 'term:'.$ends->format('Uu')));
    }

    /**
     * @param  callable(?Invoice): void  $collect
     * @param  list<array{0: 'trial_ending'|'trial_ended'|'invoice_due'|'plan_change_kept', 1: array<string, string|int>}>  $notices
     */
    private function closePeriod(Subscription $sub, callable $collect, array &$notices): void
    {
        $from = CarbonImmutable::parse($sub->period_start);
        $to = CarbonImmutable::parse($sub->period_end);
        $this->meter->reconcile($from, $to);
        // the month just ended is billed at the terms it ran under (the copy taken when the term began)
        $plan = $this->plans->forSubscription($sub);
        $overage = $this->invoices->overageLine($plan, $this->meter->billable($from, $to), $plan->includedOrders, $from, $to,
            Subscriptions::overageCap($sub), Subscriptions::overageCarry($sub));
        $next = $sub->cycle + 1;

        if ($to->greaterThanOrEqualTo(CarbonImmutable::parse($sub->term_ends_at))) {
            if ($sub->cancel_at_period_end) {
                $sub->forceFill(['status' => SubscriptionStatus::Cancelled, 'ended_at' => $to, 'cancel_at_period_end' => false]);
                if ($overage !== null) {
                    $collect($this->invoices->issue($sub, $sub->plan, $sub->interval, InvoiceKind::Overage, [$overage], $from, $to, 'overage:'.$to->format('Uu')));
                }

                return;
            }
            $interval = $sub->pending_interval ?? $sub->interval;
            $planKey = $sub->pending_plan ?? $sub->plan;
            $billing = $this->plans->billingCurrency($sub->workspace_id);
            $note = null;
            if ($sub->pending_plan !== null && $sub->pending_plan !== $sub->plan && $this->plans->find($sub->pending_plan)?->in($billing) === null) {
                // the plan chosen for the next term isn't sold in the billing currency (it changed since, or HQ stopped
                // selling it there): never a silent drop. The next term stays on the current plan and interval, the
                // reason is kept for the billing page, the owners get an email, the workspace's log a line.
                $note = ['kind' => 'pending_plan_not_sold', 'plan' => $sub->pending_plan, 'kept' => $sub->plan, 'currency' => $billing, 'at' => $to->toIso8601String()];
                $planKey = $sub->plan;
                $interval = $sub->interval;
            }
            $termEnd = CarbonImmutable::parse($sub->anchor_at)->addMonthsNoOverflow($next + ($interval === Interval::Year ? 12 : 1));
            // a renewal: the next term takes the plan's terms as they are now (a price changed in HQ applies from here),
            // in the workspace's billing currency as it is now
            $before = Plans::subscriptionCurrency($sub);
            $renewed = $this->plans->snapshot($sub, $planKey, $billing);
            $sub->forceFill(['interval' => $interval, 'pending_plan' => null, 'pending_interval' => null, 'term_ends_at' => $termEnd, 'renewal_note' => $note]);
            if ($note !== null) {
                $this->audit->workspace($sub->workspace_id, 'billing.pending_change_kept', null, data: $note);
                $notices[] = ['plan_change_kept', ['plan' => $this->plans->get($note['plan'])->name, 'kept' => $renewed->name, 'currency' => $billing]];
            }
            $lines = [$this->invoices->planLine($renewed, $interval, $to, $termEnd)];
            if ($overage !== null && $renewed->currency !== $before) {
                // the month that ended ran in the old currency: its own invoice, never two currencies on one
                $collect($this->invoices->issue($sub, $sub->plan, $sub->interval, InvoiceKind::Overage, [$overage], $from, $to, 'overage:'.$to->format('Uu'), $before));
            } elseif ($overage !== null) {
                $lines[] = $overage;
            }
            $invoice = $this->invoices->issue($sub, $renewed->key, $interval, InvoiceKind::Subscription, $lines, $from, $termEnd, 'term:'.$to->format('Uu'));
        } else {
            $invoice = $overage !== null ? $this->invoices->issue($sub, $sub->plan, $sub->interval, InvoiceKind::Overage, [$overage], $from, $to, 'overage:'.$to->format('Uu')) : null;
        }

        $sub->forceFill(['cycle' => $next, 'period_start' => $to, 'period_end' => Subscriptions::periodEnd($sub, $next)]);
        $collect($invoice);
    }

    /** @param list<string> $charges */
    private function dunning(Subscription $sub, CarbonImmutable $now, bool $hasMethod, array &$charges): void
    {
        $since = CarbonImmutable::parse($sub->past_due_since ?? $now);
        if ($since->addDays(max(1, (int) config('billing.dunning.cancel_after_days', 30)))->lessThanOrEqualTo($now)) {
            $sub->forceFill(['status' => SubscriptionStatus::Cancelled, 'ended_at' => $now, 'next_retry_at' => null, 'cancel_at_period_end' => false]);

            return;
        }
        if ($sub->next_retry_at === null || CarbonImmutable::parse($sub->next_retry_at)->greaterThan($now)) {
            return;
        }
        $open = $this->invoices->oldestOpen();
        if ($hasMethod && $open !== null) {
            $charges[] = $open->id;
        }
        $retries = array_values(array_map('intval', (array) config('billing.dunning.retry_days', [])));
        $done = $sub->retries + 1;
        $sub->forceFill(['retries' => $done, 'next_retry_at' => isset($retries[$done]) ? $since->addDays($retries[$done]) : null]);
    }
}
