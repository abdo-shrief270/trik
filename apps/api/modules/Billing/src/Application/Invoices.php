<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\Discount;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\Money;
use Modules\Billing\Domain\Plan;
use Modules\Billing\Infrastructure\Models\Coupon;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Subscription;
use Throwable;

/**
 * Issues invoices (call inside the transaction that holds the subscription's row lock, in the workspace, and save the
 * subscription afterwards: a code's remaining invoices count down on it):
 *  - lines: the plan's price for a term (`plan`, at the terms the subscription took for it), orders past the bundle (`overage`), an upgrade's difference
 *    (`proration`); the coupon takes its amount off the plan line only (`discount`), and counts down its invoices;
 *  - in the subscription's currency (#147): its terms' prices, the credit in that currency, a fixed code only when its
 *    amount is in that currency (otherwise it waits, without counting down, for an invoice in its currency);
 *  - VAT (`billing.vat`, off by default) on the total after the discount, rounded half up to the minor unit, by the
 *    invoice's currency (Vat: EGP carries Egyptian VAT whatever the declared country; SAR, AED and USD none until Trik
 *    registers there);
 *  - the workspace's credit pays what it can; an invoice with nothing left to pay is paid at once;
 *  - numbered `TRK-<year>-<6 digits>` from the catalog's sequence (unique across shards; a rolled-back invoice leaves a gap);
 *  - the organization's billing contact (#371) is copied on, as it was when issued;
 *  - `idempotency_key` per workspace: issuing the same period's invoice twice returns the first one.
 */
final class Invoices
{
    private const string CODE = 'Code ';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Credits $credits,
        private readonly BillingContacts $contacts,
        private readonly Plans $plans,
        private readonly Coupons $coupons,
    ) {}

    /**
     * @param  list<array{type: string, description: string, quantity: int, unit_amount: int, amount: int}>  $lines
     * @param  string|null  $currency  the lines' currency when it isn't the subscription's (a month that ended before a renewal changed it)
     */
    public function issue(Subscription $sub, string $plan, Interval $interval, InvoiceKind $kind, array $lines, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, string $key, ?string $currency = null): Invoice
    {
        $existing = Invoice::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        $currency ??= Plans::subscriptionCurrency($sub);
        $discount = 0;
        $coupon = $sub->coupon_kind !== null ? new Discount($sub->coupon_kind === 'fixed' ? 'fixed' : 'percent', (int) $sub->coupon_value, $sub->coupon_cycles_left,
            $sub->coupon_kind === 'fixed' ? ($sub->coupon_currency ?? 'EGP') : null) : null;
        if ($coupon !== null && ! $coupon->usableIn($currency)) {
            $coupon = null; // a fixed amount in another currency: not converted, kept for an invoice in its own
        }
        $planAmount = array_sum(array_map(fn (array $l): int => $l['type'] === 'plan' ? $l['amount'] : 0, $lines));
        if ($coupon !== null && $planAmount > 0 && $coupon->applies()) {
            $discount = $coupon->off($planAmount);
            if ($discount > 0) {
                $lines[] = ['type' => 'discount', 'description' => self::CODE.$sub->coupon_code, 'quantity' => 1, 'unit_amount' => -$discount, 'amount' => -$discount];
            }
            if ($sub->coupon_cycles_left !== null) {
                $left = $sub->coupon_cycles_left - 1;
                // the caller saves the subscription (Subscriptions::save)
                $sub->forceFill($left > 0 ? ['coupon_cycles_left' => $left] : ['coupon_code' => null, 'coupon_kind' => null, 'coupon_value' => null, 'coupon_cycles_left' => null]);
            }
        }

        $subtotal = array_sum(array_map(fn (array $l): int => $l['type'] === 'discount' ? 0 : $l['amount'], $lines));
        $taxable = max(0, $subtotal - $discount);
        // by the invoice's currency, whatever the declared country: Egyptian VAT on EGP, none on SAR, AED or USD (Vat)
        $rate = Vat::rate($currency);
        $tax = Money::basisPoints($taxable, $rate);
        $total = $taxable + $tax;
        $now = CarbonImmutable::now();

        $invoice = Invoice::query()->create([
            'number' => $this->nextNumber($now),
            'kind' => $kind,
            'status' => InvoiceStatus::Open,
            'currency' => $currency,
            'plan' => $plan,
            'interval' => $interval,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax_rate_basis_points' => $rate,
            'tax' => $tax,
            'total' => $total,
            'credit_applied' => 0,
            'amount_due' => $total,
            'billing_contact' => $this->contacts->forWorkspace($this->tenant->require()),
            'idempotency_key' => $key,
            'issued_at' => $now,
            'due_at' => $now->addDays(max(0, (int) config('billing.invoice_due_days', 7))),
        ]);

        $credit = $this->credits->apply($total, $currency, $invoice->id, $invoice->number);
        if ($credit > 0 || $total === 0) {
            $invoice->forceFill(['credit_applied' => $credit, 'amount_due' => $total - $credit])->save();
            if ($invoice->amount_due === 0) {
                $invoice->forceFill(['status' => InvoiceStatus::Paid, 'paid_at' => $now])->save();
            }
        }

        return $invoice;
    }

    /**
     * The plan line for a term.
     *
     * @return array{type: string, description: string, quantity: int, unit_amount: int, amount: int}
     */
    public function planLine(Plan $plan, Interval $interval, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $price = $plan->price($interval);

        return ['type' => 'plan', 'description' => "{$plan->name} plan, ".($interval === Interval::Year ? 'yearly' : 'monthly')
            .' ('.$from->toDateString().' to '.$to->toDateString().')', 'quantity' => 1, 'unit_amount' => $price, 'amount' => $price];
    }

    /**
     * Orders past the bundle, at the overage price of the terms the period ran under, up to what the subscription's
     * overage setting let through (billableOverage()).
     *
     * @param  array{used: int, billed: int}|null  $carry  the period's last setting change (Subscriptions::overageCarry)
     * @return array{type: string, description: string, quantity: int, unit_amount: int, amount: int}|null
     */
    public function overageLine(Plan $plan, int $used, int $included, CarbonImmutable $from, CarbonImmutable $to, ?int $cap = null, ?array $carry = null): ?array
    {
        $over = self::billableOverage($used, $included, $cap, $carry);
        if ($over === 0) {
            return null;
        }
        $price = $plan->overagePrice;

        return ['type' => 'overage', 'description' => "Orders past the {$included}-order bundle (".$from->toDateString().' to '.$to->toDateString().')'
            .($over < max(0, $used - $included) ? ", capped at {$over}" : ''),
            'quantity' => $over, 'unit_amount' => $price, 'amount' => $over * $price];
    }

    /**
     * Orders past the bundle that are billed (#147): all of them (allow, $cap null), or at most $cap (0 when extra orders
     * are blocked). When the setting changed during the period ($carry: the orders counted and the extra orders billable
     * at that moment), what was billable then stays billed, and the extra orders since are billed only up to what the
     * new setting still allows: lowering the setting before the period closes can't drop orders already let through,
     * and raising it can't bill orders that were held back.
     *
     * @param  array{used: int, billed: int}|null  $carry
     */
    public static function billableOverage(int $used, int $included, ?int $cap, ?array $carry = null): int
    {
        if ($carry === null) {
            $over = max(0, $used - $included);

            return $cap === null ? $over : min($over, max(0, $cap));
        }
        $since = max(0, $used - max($carry['used'], $included));
        $room = $cap === null ? $since : max(0, $cap - $carry['billed']);

        return $carry['billed'] + min($since, $room);
    }

    /**
     * Would one more order past those counted ($used, not counting it) go beyond what the setting lets through? Then its
     * confirmation doesn't start (BillingGate::confirmationBlocked). Never with allow, never within the bundle.
     *
     * @param  array{used: int, billed: int}|null  $carry
     */
    public static function overageReached(int $used, int $included, ?int $cap, ?array $carry = null): bool
    {
        return $cap !== null && $used >= $included && self::billableOverage($used + 1, $included, $cap, $carry) === self::billableOverage($used, $included, $cap, $carry);
    }

    public function markPaid(Invoice $invoice): void
    {
        $invoice->forceFill(['status' => InvoiceStatus::Paid, 'paid_at' => now()])->save();
    }

    /**
     * Voids the workspace's open invoices of a kind (a new plan choice replaces an unpaid one). Credit already applied
     * to a voided invoice goes back to the balance (the next invoice uses it again), and so does a code's use to the
     * subscription: a checkout that was left must not eat a "once" code. A code that isn't for $planKey and was never
     * paid with leaves the subscription, and can be typed again. Under the subscription's lock (the caller saves it).
     */
    public function voidOpen(InvoiceKind $kind, Subscription $sub, string $planKey): void
    {
        Invoice::query()->where('status', InvoiceStatus::Open)->where('kind', $kind)->lockForUpdate()->get()
            ->each(function (Invoice $i) use ($sub): void {
                $this->giveCodeBack($i, $sub);
                $i->forceFill(['status' => InvoiceStatus::Void, 'voided_at' => now()])->save();
                if ($i->credit_applied > 0) {
                    $this->credits->grant($i->credit_applied, $i->currency, "Returned from void invoice {$i->number}", null, $i->id);
                }
            });

        $code = $sub->coupon_code;
        if ($code !== null && ! $this->coupons->isFor($code, $planKey) && ! $this->codeBilled($code)) {
            $sub->forceFill(['coupon_code' => null, 'coupon_kind' => null, 'coupon_value' => null, 'coupon_cycles_left' => null, 'coupon_currency' => null]);
            $this->releaseUnusedCode($code);
        }
    }

    /** The code an invoice was issued with, from its discount line. */
    public static function codeOf(Invoice $invoice): ?string
    {
        foreach ($invoice->lines as $line) {
            if ($line['type'] === 'discount' && str_starts_with($line['description'], self::CODE)) {
                return substr($line['description'], strlen(self::CODE));
            }
        }

        return null;
    }

    /**
     * A code that left the subscription can be typed again when no invoice was billed with it (its use is given back on
     * the catalog, once the change is committed).
     */
    public function releaseUnusedCode(string $code): void
    {
        DB::afterCommit(function () use ($code): void {
            try {
                if (! $this->codeBilled($code)) {
                    $this->coupons->release($code, $this->tenant->require());
                }
            } catch (Throwable $e) {
                report($e); // the plan change stands: only the code's use isn't given back
            }
        });
    }

    /** Does an invoice that counts (open or paid) carry the code? */
    private function codeBilled(string $code): bool
    {
        return Invoice::query()->where('status', '!=', InvoiceStatus::Void)->where('discount', '>', 0)->get(['id', 'lines'])
            ->contains(fn (Invoice $i): bool => self::codeOf($i) === $code);
    }

    /** The voided invoice's use of a code counts again, unless another code took its place. */
    private function giveCodeBack(Invoice $invoice, Subscription $sub): void
    {
        $code = self::codeOf($invoice);
        if ($code === null) {
            return;
        }
        if ($sub->coupon_code === $code) {
            if ($sub->coupon_cycles_left !== null) {
                $sub->forceFill(['coupon_cycles_left' => $sub->coupon_cycles_left + 1]);
            }

            return;
        }
        if ($sub->coupon_code !== null) {
            $this->releaseUnusedCode($code);

            return;
        }
        $coupon = Coupon::query()->where('code', $code)->first();
        if ($coupon !== null) {
            $sub->forceFill(['coupon_code' => $code, 'coupon_kind' => $coupon->kind, 'coupon_value' => $coupon->value, 'coupon_cycles_left' => 1,
                'coupon_currency' => $coupon->kind === 'fixed' ? ($coupon->currency ?? 'EGP') : null]);
        }
    }

    /**
     * Uses the credit balance on open invoices, oldest first, each from the credit in its own currency; returns the ones
     * now paid in full (the caller tells Subscriptions::invoicePaid). Under the subscription's lock, like every use of
     * credit.
     *
     * @return list<Invoice>
     */
    public function applyCreditToOpen(): array
    {
        $paid = [];
        foreach (Invoice::query()->where('status', InvoiceStatus::Open)->orderBy('issued_at')->orderBy('id')->lockForUpdate()->get() as $invoice) {
            $used = $this->credits->apply($invoice->amount_due, $invoice->currency, $invoice->id, $invoice->number);
            if ($used === 0) {
                continue; // no credit left in this invoice's currency (another currency's may pay a later one)
            }
            $invoice->forceFill(['credit_applied' => $invoice->credit_applied + $used, 'amount_due' => $invoice->amount_due - $used])->save();
            if ($invoice->amount_due === 0) {
                $this->markPaid($invoice);
                $paid[] = $invoice;
            }
        }

        return $paid;
    }

    public function oldestOpen(): ?Invoice
    {
        return Invoice::query()->where('status', InvoiceStatus::Open)->orderBy('issued_at')->orderBy('id')->first();
    }

    /**
     * What an email about the invoice says, in minor units: what it is for, tax, credit used and what is left to pay.
     * `amount` is the same in words: v1.7.0 reads it, so an email queued now can still be sent after a rollback.
     *
     * @return array<string, string|int>
     */
    public function forMail(Invoice $i): array
    {
        $of = fn (string $type): int => array_sum(array_map(fn (array $l): int => $l['type'] === $type ? $l['amount'] : 0, $i->lines));

        return [
            'invoice' => $i->id, 'number' => $i->number, 'currency' => $i->currency, 'interval' => $i->interval->value,
            'plan' => $this->plans->find($i->plan)->name ?? ucfirst($i->plan),
            'plan_minor' => $of('plan'), 'overage_minor' => $of('overage'), 'proration_minor' => $of('proration'),
            'discount_minor' => $i->discount, 'tax_minor' => $i->tax, 'tax_rate' => $i->tax_rate_basis_points,
            'credit_minor' => $i->credit_applied, 'amount_minor' => $i->amount_due,
            'amount' => Money::format($i->amount_due, $i->currency), 'due' => $i->due_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function present(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'kind' => $i->kind->value,
            'status' => $i->status->value,
            'currency' => $i->currency,
            'plan' => $i->plan,
            'interval' => $i->interval->value,
            'period' => ['start' => $i->period_start->toIso8601String(), 'end' => $i->period_end->toIso8601String()],
            'lines' => array_values($i->lines),
            'subtotal' => $i->subtotal,
            'discount' => $i->discount,
            'tax_rate_basis_points' => $i->tax_rate_basis_points,
            'tax' => $i->tax,
            'total' => $i->total,
            'credit_applied' => $i->credit_applied,
            'amount_due' => $i->status === InvoiceStatus::Open ? $i->amount_due : 0,
            'billing_contact' => $i->billing_contact,
            'issued_at' => $i->issued_at->toIso8601String(),
            'due_at' => $i->due_at->toIso8601String(),
            'paid_at' => $i->paid_at?->toIso8601String(),
            'voided_at' => $i->voided_at?->toIso8601String(),
        ];
    }

    private function nextNumber(CarbonImmutable $now): string
    {
        $n = (int) (Catalog::connection()->selectOne("select nextval('billing_invoice_numbers') as n")->n ?? 0);

        return sprintf('%s-%d-%06d', (string) config('billing.invoice_prefix', 'TRK'), $now->year, $n);
    }
}
