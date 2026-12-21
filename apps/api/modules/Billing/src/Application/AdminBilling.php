<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\Discount;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Payment;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Throwable;

/**
 * Billing in Trik HQ: a workspace's subscription, usage, invoices, payments and credit (platform.workspaces.view), and
 * the money actions (platform.billing.manage, a fresh authenticator code, a reason, audited in the platform log):
 * extend or reopen a trial, grant credit (applied to open invoices first), apply a code. Each runs in the workspace.
 */
final class AdminBilling
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Subscriptions $subscriptions,
        private readonly Invoices $invoices,
        private readonly Credits $credits,
        private readonly Coupons $coupons,
        private readonly ChangePlan $change,
        private readonly UsageMeter $meter,
        private readonly Plans $plans,
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly BillingCurrencies $currencies,
    ) {}

    /** @return array<string, mixed> */
    public function show(string $workspaceId): array
    {
        return $this->tenant->run($workspaceId, function () use ($workspaceId): array {
            $sub = $this->subscriptions->current();
            $usage = null;
            if ($sub !== null) {
                $from = CarbonImmutable::parse($sub->period_start);
                $to = CarbonImmutable::parse($sub->period_end);
                $usage = ['period' => ['start' => $from->toIso8601String(), 'end' => $to->toIso8601String()], 'used' => $this->meter->count($from, $to),
                    'included' => $sub->status === SubscriptionStatus::Trialing ? $sub->trial_included_orders : $this->plans->forSubscription($sub)->includedOrders];
            }

            return [
                // the currency the workspace is billed in from its next term, and why (#147: country, payment lock, HQ)
                'billing_currency' => $this->currencies->describe($workspaceId),
                'subscription' => $sub !== null ? $this->subscriptions->present($sub, $this->credits, $this->invoices) : null,
                'usage' => $usage,
                'invoices' => Invoice::query()->orderByDesc('id')->limit(24)->get()->map(fn (Invoice $i): array => $this->invoices->present($i))->values()->all(),
                'payments' => Payment::query()->orderByDesc('id')->limit(20)->get()->map(fn (Payment $p): array => [
                    'id' => $p->id, 'invoice_id' => $p->invoice_id, 'gateway' => $p->gateway, 'method' => $p->method, 'status' => $p->status->value,
                    'amount' => $p->amount, 'currency' => $p->currency, 'failure_code' => $p->failure_code, 'created_at' => $p->created_at?->toIso8601String(),
                    'completed_at' => $p->completed_at?->toIso8601String(),
                ])->values()->all(),
                'payment_methods' => PaymentMethod::query()->count(),
                'credit' => ['balance' => $sub !== null ? $this->credits->balance(Plans::subscriptionCurrency($sub)) : 0, 'currency' => $sub !== null ? Plans::subscriptionCurrency($sub) : null,
                    'balances' => (object) $this->credits->balances(), 'entries' => $this->credits->history()],
            ];
        });
    }

    /** More trial days; a trial that ended without a plan is reopened for that many days from now. */
    public function extendTrial(string $workspaceId, int $days, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $days, $reason): void {
            DB::transaction(function () use ($workspaceId, $days, $reason): void {
                $sub = $this->subscriptions->lock();
                $before = $sub->trial_ends_at?->toIso8601String();
                if ($sub->status === SubscriptionStatus::Trialing) {
                    $ends = CarbonImmutable::parse($sub->trial_ends_at ?? $sub->period_end)->addDays($days);
                } elseif ($sub->status === SubscriptionStatus::Expired) {
                    $ends = CarbonImmutable::now()->addDays($days);
                    $sub->forceFill(['status' => SubscriptionStatus::Trialing, 'ended_at' => null]);
                } else {
                    throw Problem::conflict('not-in-trial', 'Only a trial, or a trial that ended without a plan, can be extended.');
                }
                $sub->forceFill(['trial_ends_at' => $ends, 'period_end' => $ends, 'term_ends_at' => $ends, 'trial_reminders_sent' => 0]);
                $this->subscriptions->save($sub);
                $this->audit->record('billing.trial_extended', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
                    ['days' => $days, 'before' => $before, 'after' => $ends->toIso8601String()]);
            });
        });
    }

    /**
     * Credit in minor units of $currency (default: the subscription's currency): pays open invoices in that currency
     * (oldest first), the rest waits for the next ones.
     */
    public function grantCredit(string $workspaceId, int $amount, ?string $currency, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $amount, $currency, $reason): void {
            DB::transaction(function () use ($workspaceId, $amount, $currency, $reason): void {
                $sub = $this->subscriptions->lock();
                $currency ??= Plans::subscriptionCurrency($sub);
                $this->credits->grant($amount, $currency, $reason, $this->staff->userId());
                $paid = [];
                foreach ($this->invoices->applyCreditToOpen() as $invoice) {
                    $this->subscriptions->invoicePaid($invoice);
                    $paid[] = $invoice->number;
                }
                $this->audit->record('billing.credit_granted', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
                    ['amount' => $amount, 'currency' => $currency, 'invoices_paid' => $paid]);
            });
        });
    }

    /**
     * Sets ($currency, one of Plans::CURRENCIES) or clears (null) the workspace's billing-currency override (#147, owner
     * staff): it wins over the country and the payment lock, from the next term (a running paid term keeps its
     * currency; a trial's first term takes it). Audited `billing.currency_overridden` with the billing currency before
     * and after. Setting what is already set changes nothing and audits nothing.
     */
    public function setCurrency(string $workspaceId, ?string $currency, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $currency, $reason): void {
            DB::transaction(function () use ($workspaceId, $currency, $reason): void {
                $sub = $this->subscriptions->lock();
                $before = $this->currencies->describe($workspaceId);
                if ($before['override'] === $currency) {
                    return;
                }
                $sub->forceFill(['billing_currency_override' => $currency, 'billing_currency_override_at' => $currency === null ? null : now()]);
                $this->subscriptions->save($sub);
                $after = $this->currencies->describe($workspaceId);
                $this->audit->record('billing.currency_overridden', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason, [
                    'from' => $before['override'] ?? 'none', 'to' => $currency ?? 'none',
                    'billing_currency' => ['before' => $before['currency'], 'after' => $after['currency']],
                    // a running paid term keeps its currency: the new one applies when it renews
                    'applies_at' => ChangePlan::paidTermRunning($sub) ? $sub->term_ends_at->toIso8601String() : 'next_term',
                ]);
            });
        });
    }

    public function applyCoupon(string $workspaceId, string $code, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $code, $reason): void {
            $sub = $this->subscriptions->ensure();
            $currency = ChangePlan::paidTermRunning($sub) ? Plans::subscriptionCurrency($sub) : $this->plans->billingCurrency($workspaceId);
            $discount = $this->coupons->redeem($code, $sub->plan, $workspaceId, $currency);
            try {
                $this->takeCoupon($workspaceId, $code, $reason, $discount);
            } catch (Throwable $e) {
                $this->coupons->release($code, $workspaceId);
                throw $e;
            }
        });
    }

    private function takeCoupon(string $workspaceId, string $code, string $reason, Discount $discount): void
    {
        DB::transaction(function () use ($workspaceId, $code, $reason, $discount): void {
            $sub = $this->subscriptions->lock();
            $this->change->takeDiscount($sub, Coupons::normalise($code), $discount);
            $this->subscriptions->save($sub);
            $this->audit->record('billing.coupon_applied', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
                ['code' => Coupons::normalise($code), 'kind' => $discount->kind, 'value' => $discount->value, 'invoices' => $discount->cyclesLeft]);
        });
    }
}
