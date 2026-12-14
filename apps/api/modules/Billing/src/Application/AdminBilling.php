<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Payment;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;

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
    ) {}

    /** @return array<string, mixed> */
    public function show(string $workspaceId): array
    {
        return $this->tenant->run($workspaceId, function (): array {
            $sub = $this->subscriptions->current();
            $usage = null;
            if ($sub !== null) {
                $from = CarbonImmutable::parse($sub->period_start);
                $to = CarbonImmutable::parse($sub->period_end);
                $usage = ['period' => ['start' => $from->toIso8601String(), 'end' => $to->toIso8601String()], 'used' => $this->meter->count($from, $to),
                    'included' => $sub->status === SubscriptionStatus::Trialing ? $sub->trial_included_orders : $this->plans->get($sub->plan)->includedOrders];
            }

            return [
                'subscription' => $sub !== null ? $this->subscriptions->present($sub, $this->credits, $this->invoices) : null,
                'usage' => $usage,
                'invoices' => Invoice::query()->orderByDesc('id')->limit(24)->get()->map(fn (Invoice $i): array => $this->invoices->present($i))->values()->all(),
                'payments' => Payment::query()->orderByDesc('id')->limit(20)->get()->map(fn (Payment $p): array => [
                    'id' => $p->id, 'invoice_id' => $p->invoice_id, 'gateway' => $p->gateway, 'method' => $p->method, 'status' => $p->status->value,
                    'amount' => $p->amount, 'currency' => $p->currency, 'failure_code' => $p->failure_code, 'created_at' => $p->created_at?->toIso8601String(),
                    'completed_at' => $p->completed_at?->toIso8601String(),
                ])->values()->all(),
                'payment_methods' => PaymentMethod::query()->count(),
                'credit' => ['balance' => $this->credits->balance(), 'entries' => $this->credits->history()],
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

    /** Credit in piastres: pays open invoices (oldest first), the rest waits for the next ones. */
    public function grantCredit(string $workspaceId, int $amount, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $amount, $reason): void {
            DB::transaction(function () use ($workspaceId, $amount, $reason): void {
                $this->subscriptions->lock();
                $this->credits->grant($amount, $reason, $this->staff->userId());
                $paid = [];
                foreach (Invoice::query()->where('status', InvoiceStatus::Open)->orderBy('id')->lockForUpdate()->get() as $invoice) {
                    $used = $this->credits->apply($invoice->amount_due, $invoice->id, $invoice->number);
                    if ($used === 0) {
                        break;
                    }
                    $invoice->forceFill(['credit_applied' => $invoice->credit_applied + $used, 'amount_due' => $invoice->amount_due - $used])->save();
                    if ($invoice->amount_due === 0) {
                        $this->invoices->markPaid($invoice);
                        $this->subscriptions->invoicePaid($invoice);
                        $paid[] = $invoice->number;
                    }
                }
                $this->audit->record('billing.credit_granted', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
                    ['amount' => $amount, 'invoices_paid' => $paid]);
            });
        });
    }

    public function applyCoupon(string $workspaceId, string $code, string $reason): void
    {
        $this->tenant->run($workspaceId, function () use ($workspaceId, $code, $reason): void {
            $plan = $this->subscriptions->ensure()->plan;
            $discount = $this->coupons->redeem($code, $plan, $workspaceId);
            DB::transaction(function () use ($workspaceId, $code, $reason, $discount): void {
                $sub = $this->subscriptions->lock();
                $this->change->takeDiscount($sub, Coupons::normalise($code), $discount);
                $this->subscriptions->save($sub);
                $this->audit->record('billing.coupon_applied', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
                    ['code' => Coupons::normalise($code), 'kind' => $discount->kind, 'value' => $discount->value, 'invoices' => $discount->cyclesLeft]);
            });
        });
    }
}
