<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\Application\Jobs\ChargeInvoice;
use Modules\Billing\Domain\Discount;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\Money;
use Modules\Billing\Domain\Plan;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Workspaces\Application\AuditLog;
use Throwable;

/**
 * Self-service plan changes (#151), audited in the workspace log (`billing.plan_chosen`, `billing.cancelled`,
 * `billing.resumed`). The rules:
 *
 * - **During the trial:** choosing a plan just records it (no charge); the first invoice comes at the trial's end.
 *   `start_now` ends the trial now instead: a `start` invoice, paid at a checkout (or 0 with credit or a code).
 * - **After the trial ended, or after a cancellation:** a `start` invoice and a checkout; the term begins when it is paid.
 *   Choosing again voids the unpaid one.
 * - **Upgrade** (a dearer monthly price, same interval): at once. The difference for the time left in the term is
 *   charged now (proration, rounded down to the piastre: (new − old) × seconds left ÷ term seconds), to the saved method,
 *   else at a checkout. The new bundle counts for the whole current month. The new plan's terms are copied on now.
 * - **Downgrade, or monthly ↔ yearly:** at the end of the term (`pending_change`), no refund. Choosing the current plan
 *   again drops a pending change.
 * - **past_due:** no changes until the open invoice is paid (409 `billing-past-due`).
 * - Choosing a plan also resumes a subscription set to cancel. A code (#292) is redeemed first (422 `coupon-invalid`).
 * - **Currency (#147):** a paid term that is running changes plan in the subscription's currency (an upgrade compares
 *   prices in one currency); otherwise (the trial, after it ended or a cancellation) the plan is priced in the
 *   workspace's billing currency. A plan not sold in that currency is refused like an unknown one (422).
 */
final class ChangePlan
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Subscriptions $subscriptions,
        private readonly Plans $plans,
        private readonly Invoices $invoices,
        private readonly Coupons $coupons,
        private readonly Payments $payments,
        private readonly AuditLog $audit,
        private readonly UsageMeter $meter,
    ) {}

    /**
     * @return array{invoice: Invoice|null, checkout: array{payment_id: string, gateway: string, url: string}|null, charging: bool}
     *
     * @throws Problem
     */
    public function choose(string $planKey, Interval $interval, ?string $coupon, bool $startNow, string $actorId, ?string $email): array
    {
        $workspaceId = $this->tenant->require();
        $current = $this->subscriptions->ensure();
        $currency = self::paidTermRunning($current) ? Plans::subscriptionCurrency($current) : $this->plans->billingCurrency($workspaceId);
        $plan = $this->plans->offer($planKey, $currency) ?? throw Problem::invalid(['plan' => ['Unknown plan, or not offered in '.$currency.'.']]);
        if ($current->status === SubscriptionStatus::PastDue) {
            throw Problem::conflict('billing-past-due', 'Pay the open invoice before changing the plan.');
        }
        if ($coupon !== null && $this->onLeftCheckout($coupon)) {
            // typed again after leaving the checkout: this workspace's use of it comes back with that invoice
            $this->coupons->checkAgain($coupon, $plan->key, $currency);
            $coupon = null;
        }
        $discount = $coupon !== null && $coupon !== '' ? $this->coupons->redeem($coupon, $plan->key, $workspaceId, $currency) : null;

        try {
            [$invoice, $charge] = $this->apply($plan, $interval, $discount, $coupon, $startNow, $actorId);
        } catch (Throwable $e) {
            if ($discount !== null && $coupon !== null) {
                $this->coupons->release($coupon, $workspaceId); // nothing changed: the code's use is given back
            }
            throw $e;
        }

        if ($charge && $invoice !== null) {
            ChargeInvoice::dispatch($invoice->id);

            return ['invoice' => $invoice, 'checkout' => null, 'charging' => true];
        }
        $checkout = $invoice !== null && $invoice->status === InvoiceStatus::Open ? $this->payments->checkout($invoice, $email) : null;

        return ['invoice' => $invoice, 'checkout' => $checkout, 'charging' => false];
    }

    /**
     * The change itself, under the subscription's lock.
     *
     * @return array{0: Invoice|null, 1: bool} the invoice issued, and whether to charge it to the saved method
     */
    private function apply(Plan $plan, Interval $interval, ?Discount $discount, ?string $coupon, bool $startNow, string $actorId): array
    {
        return DB::transaction(function () use ($plan, $interval, $discount, $coupon, $startNow, $actorId): array {
            $sub = $this->subscriptions->lock();
            if ($sub->status === SubscriptionStatus::PastDue) {
                throw Problem::conflict('billing-past-due', 'Pay the open invoice before changing the plan.');
            }
            if (self::paidTermRunning($sub) && Plans::subscriptionCurrency($sub) !== $plan->currency) {
                // the term started in another currency between the read and the lock: choose again
                throw Problem::conflict('billing-currency-changed', 'The subscription\'s currency changed. Reload and choose again.');
            }
            if ($discount !== null && $coupon !== null) {
                $this->takeDiscount($sub, Coupons::normalise($coupon), $discount);
            }
            // a new choice answers the last renewal's note (a pending plan that wasn't sold in the billing currency)
            $sub->forceFill(['renewal_note' => null]);
            $now = CarbonImmutable::now();
            $from = ['plan' => $sub->plan, 'interval' => $sub->interval->value, 'status' => $sub->status->value];
            $invoice = null;
            $charge = false;

            if ($sub->status === SubscriptionStatus::Trialing && ! $startNow) {
                // a checkout left earlier must not start the plan of that time: paid later, its money is credit
                $this->invoices->voidOpen(InvoiceKind::Start, $sub, $plan->key);
                $this->plans->snapshot($sub, $plan->key, $plan->currency);
                $sub->forceFill(['interval' => $interval, 'plan_chosen_at' => $now, 'cancel_at_period_end' => false, 'cancelled_at' => null]);
                $this->subscriptions->save($sub);
            } elseif (! $sub->status->isRunning() || $sub->status === SubscriptionStatus::Trialing) {
                // a new term, paid before it starts
                $this->invoices->voidOpen(InvoiceKind::Start, $sub, $plan->key);
                // nothing is running: the new term is billed in the currency the plan was chosen in
                if ($sub->status === SubscriptionStatus::Trialing) {
                    // chosen, whether or not the payment goes through: if the checkout is left, the trial goes on and its
                    // end bills this plan (BillingCycle), not the trial's own
                    $this->plans->snapshot($sub, $plan->key, $plan->currency);
                    $sub->forceFill(['interval' => $interval]);
                }
                $sub->forceFill(['plan_chosen_at' => $now, 'cancel_at_period_end' => false, 'cancelled_at' => null, 'currency' => $plan->currency]);
                $this->subscriptions->save($sub);
                $end = $now->addMonthsNoOverflow($interval === Interval::Year ? 12 : 1);
                $invoice = $this->invoices->issue($sub, $plan->key, $interval, InvoiceKind::Start, [$this->invoices->planLine($plan, $interval, $now, $end)], $now, $end, 'start:'.Str::uuid7());
                $this->subscriptions->save($sub);
                if ($invoice->status === InvoiceStatus::Paid) {
                    $this->subscriptions->startTerm($sub, $plan->key, $interval, $now, $plan->currency);
                }
            } else {
                // the terms the running term was bought at, against the new plan's price now
                $old = $this->plans->forSubscription($sub);
                $sub->forceFill(['cancel_at_period_end' => false, 'cancelled_at' => null, 'plan_chosen_at' => $now]);
                if ($plan->key === $sub->plan && $interval === $sub->interval) {
                    $sub->forceFill(['pending_plan' => null, 'pending_interval' => null]);
                } elseif ($interval === $sub->interval && $plan->monthlyPrice > $old->monthlyPrice) {
                    $termEnd = CarbonImmutable::parse($sub->term_ends_at);
                    // the term's real length (a 31st anchor's February term is 28 days, not "the end minus a month")
                    $termStart = Subscriptions::termStart($sub);
                    $amount = Money::prorate($plan->price($interval) - $old->price($interval), (int) $now->diffInSeconds($termEnd, true), (int) $termStart->diffInSeconds($termEnd, true));
                    $this->plans->snapshot($sub, $plan->key, $plan->currency);
                    $sub->forceFill(['pending_plan' => null, 'pending_interval' => null]);
                    if ($amount > 0) {
                        $invoice = $this->invoices->issue($sub, $plan->key, $interval, InvoiceKind::Proration, [[
                            'type' => 'proration', 'description' => "Upgrade from {$old->name} to {$plan->name} for the rest of the term (".$now->toDateString().' to '.$termEnd->toDateString().')',
                            'quantity' => 1, 'unit_amount' => $amount, 'amount' => $amount,
                        ]], $now, $termEnd, 'proration:'.Str::uuid7());
                        $charge = $invoice->status === InvoiceStatus::Open && PaymentMethod::query()->exists();
                    }
                } else {
                    $sub->forceFill(['pending_plan' => $plan->key === $sub->plan ? null : $plan->key, 'pending_interval' => $interval === $sub->interval ? null : $interval]);
                }
                $this->subscriptions->save($sub);
            }

            $this->audit->workspace($sub->workspace_id, 'billing.plan_chosen', $actorId, data: [
                'from' => $from, 'plan' => $plan->key, 'interval' => $interval->value, 'start_now' => $startNow,
                'invoice' => $invoice?->number, 'coupon' => $discount !== null ? $sub->coupon_code : null,
            ]);
            // and the organization's log (#373): billing changes of its workspaces
            $this->audit->workspaceOrganization($sub->workspace_id, 'billing.plan_chosen', $actorId, ['from' => $from, 'plan' => $plan->key, 'interval' => $interval->value]);

            return [$invoice, $charge];
        });
    }

    private function onLeftCheckout(string $code): bool
    {
        return Invoice::query()->where('status', InvoiceStatus::Open)->where('kind', InvoiceKind::Start)->get()
            ->contains(fn (Invoice $i): bool => Invoices::codeOf($i) === Coupons::normalise($code));
    }

    public function cancel(string $actorId): void
    {
        DB::transaction(function () use ($actorId): void {
            $sub = $this->subscriptions->lock();
            if (! $sub->status->isRunning() || $sub->cancel_at_period_end) {
                throw Problem::conflict('subscription-not-running', 'There is nothing to cancel.');
            }
            $sub->forceFill(['cancel_at_period_end' => true, 'cancelled_at' => now(), 'pending_plan' => null, 'pending_interval' => null]);
            $this->subscriptions->save($sub);
            $this->audit->workspace($sub->workspace_id, 'billing.cancelled', $actorId, data: ['plan' => $sub->plan, 'ends_at' => $sub->term_ends_at->toIso8601String()]);
            $this->audit->workspaceOrganization($sub->workspace_id, 'billing.cancelled', $actorId, ['plan' => $sub->plan]);
        });
    }

    public function resume(string $actorId): void
    {
        DB::transaction(function () use ($actorId): void {
            $sub = $this->subscriptions->lock();
            if (! $sub->status->isRunning() || ! $sub->cancel_at_period_end) {
                throw Problem::conflict('subscription-not-cancelling', 'The subscription is not set to cancel.');
            }
            $sub->forceFill(['cancel_at_period_end' => false, 'cancelled_at' => null]);
            $this->subscriptions->save($sub);
            $this->audit->workspace($sub->workspace_id, 'billing.resumed', $actorId, data: ['plan' => $sub->plan]);
            $this->audit->workspaceOrganization($sub->workspace_id, 'billing.resumed', $actorId, ['plan' => $sub->plan]);
        });
    }

    /**
     * What happens past the plan's bundle (#147), audited as `billing.overage_changed`: `allow` (every extra order is
     * billed at the overage price), `cap` (at most $cap extra orders are billed in a period; past them new orders are not
     * sent for confirmation), `block` (no extra orders: new confirmations stop at the bundle). From now on, for the
     * current period too. The extra orders billable under the old setting so far stay billed (`overage_carry`:
     * Invoices::billableOverage), so a change before the period closes neither drops orders already let through nor
     * bills orders that were held back.
     */
    public function setOverage(string $mode, ?int $cap, string $actorId): void
    {
        DB::transaction(function () use ($mode, $cap, $actorId): void {
            $sub = $this->subscriptions->lock();
            $before = ['mode' => $sub->overage_mode, 'cap' => $sub->overage_cap];
            $oldCap = Subscriptions::overageCap($sub);
            $sub->forceFill(['overage_mode' => $mode, 'overage_cap' => $mode === 'cap' ? $cap : null]);
            if (! $sub->isDirty()) {
                return;
            }
            // what the period counted and billed so far, under the setting that applied until now
            $from = CarbonImmutable::parse($sub->period_start);
            // the orders that count towards the overage: those held back by the setting are not billed (UsageMeter::billable)
            $used = $this->meter->billable($from, CarbonImmutable::parse($sub->period_end));
            $billed = Invoices::billableOverage($used, $this->plans->forSubscription($sub)->includedOrders, $oldCap, Subscriptions::overageCarry($sub));
            $sub->forceFill(['overage_carry' => ['period_start' => $from->getTimestamp(), 'used' => $used, 'billed' => $billed]]);
            $this->subscriptions->save($sub);
            $after = ['mode' => $sub->overage_mode, 'cap' => $sub->overage_cap];
            $this->audit->workspace($sub->workspace_id, 'billing.overage_changed', $actorId, data: ['from' => $before, 'to' => $after]);
            $this->audit->workspaceOrganization($sub->workspace_id, 'billing.overage_changed', $actorId, ['from' => $before, 'to' => $after]);
        });
    }

    /** Puts a redeemed code's terms on the subscription (a new code replaces the old one, which is free again if no bill used it). */
    public function takeDiscount(Subscription $sub, string $code, Discount $discount): void
    {
        if ($sub->coupon_code !== null && $sub->coupon_code !== $code && ! $this->invoices->codeBilled($sub->coupon_code)) {
            $this->invoices->releaseUnusedCode($sub->coupon_code); // on an open invoice it waits: voiding that gives it back (once)
        }
        $sub->forceFill(['coupon_code' => $code, 'coupon_kind' => $discount->kind, 'coupon_value' => $discount->value, 'coupon_cycles_left' => $discount->cyclesLeft,
            'coupon_currency' => $discount->kind === 'fixed' ? $discount->currency : null]);
    }

    /** A paid term is running (active or past due, not the trial): its currency holds until it renews. */
    public static function paidTermRunning(Subscription $sub): bool
    {
        return $sub->status->isRunning() && $sub->status !== SubscriptionStatus::Trialing;
    }
}
