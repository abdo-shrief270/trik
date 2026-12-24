<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\Contracts\CheckoutRequest;
use Modules\Billing\Application\Contracts\GatewayEvent;
use Modules\Billing\Application\Contracts\GatewayUnavailable;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\Money;
use Modules\Billing\Domain\PaymentStatus;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Payment;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Throwable;

/**
 * Collecting invoices through the gateway (#149), inside the workspace:
 *  - checkout(): a hosted page for an open invoice (the seller pays now; the payer may save the method);
 *  - chargeSaved(): the default saved method, server to server (renewals and retries, from ChargeInvoice);
 *  - settle(): the outcome, from a webhook or a charge. Idempotent: a payment settles once, a replayed webhook is a
 *    no-op; a success reported after a decline (a second try on the same checkout) still counts, a decline after a
 *    success never does. Paid: the invoice is paid and the subscription catches up (Subscriptions::invoicePaid).
 *    Failed: dunning starts (Subscriptions::paymentFailed). An amount or currency the gateway reports that differs from
 *    the payment's is never taken as paid. Money received for an invoice that is no longer open (paid another way,
 *    or void), or more than was left on it (credit paid a part meanwhile), becomes credit and pays the open invoices: it is never kept without a trace.
 * The gateway is called outside any transaction. Locks are taken in one order everywhere: the subscription, then the
 * payment, then the invoice.
 */
final class Payments
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly Subscriptions $subscriptions,
        private readonly BillingNotifier $notifier,
        private readonly Credits $credits,
        private readonly Invoices $invoices,
    ) {}

    /**
     * @return array{payment_id: string, gateway: string, url: string}
     *
     * @throws Problem 409 invoice-not-open; 503 gateway-unavailable
     */
    public function checkout(Invoice $invoice, ?string $email): array
    {
        if ($invoice->status !== InvoiceStatus::Open || $invoice->amount_due <= 0) {
            throw Problem::conflict('invoice-not-open', 'This invoice has nothing to pay.');
        }
        $gateway = $this->gateways->current();
        $payment = Payment::query()->create([
            'invoice_id' => $invoice->id, 'gateway' => $gateway->name(), 'method' => 'checkout', 'status' => PaymentStatus::Pending,
            'amount' => $invoice->amount_due, 'currency' => $invoice->currency,
        ]);

        try {
            $checkout = $gateway->checkout(new CheckoutRequest($payment->id, $invoice->amount_due, $invoice->currency,
                "Trik invoice {$invoice->number}", $email, rtrim((string) config('app.frontend_url'), '/').'/settings/billing?payment='.$payment->id));
        } catch (GatewayUnavailable $e) {
            $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_code' => 'gateway-unavailable', 'failure_message' => mb_substr($e->getMessage(), 0, 255), 'completed_at' => now()])->save();
            throw Problem::make(503, 'gateway-unavailable', 'Payments are not available right now.');
        }
        if (! Gateways::checkoutUrlAllowed($gateway->name(), $checkout->url)) {
            // never send the payer to a page off the gateway's allow-list (billing.checkout_hosts): a misconfigured or
            // compromised gateway answer would otherwise redirect them anywhere (follow-up 2026-12-22)
            $payment->forceFill(['status' => PaymentStatus::Failed, 'reference' => $checkout->reference, 'failure_code' => 'checkout-url-rejected',
                'failure_message' => 'The gateway answered a checkout page on a host that is not allowed.', 'completed_at' => now()])->save();
            report(new GatewayUnavailable("The {$gateway->name()} checkout URL is not on billing.checkout_hosts."));
            throw Problem::make(503, 'gateway-unavailable', 'Payments are not available right now.');
        }
        $payment->forceFill(['reference' => $checkout->reference, 'checkout_url' => $checkout->url])->save();

        return ['payment_id' => $payment->id, 'gateway' => $gateway->name(), 'url' => $checkout->url];
    }

    /** Charges the default saved method for an open invoice. @return bool|null paid, failed, or null (nothing to charge) */
    public function chargeSaved(string $invoiceId): ?bool
    {
        // under the invoice's lock: a charge of the same invoice already in flight (a retry racing a renewal) is not
        // started twice
        $started = DB::transaction(function () use ($invoiceId): ?array {
            $this->subscriptions->lock();
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
            $method = PaymentMethod::query()->orderByDesc('is_default')->orderByDesc('created_at')->first();
            if ($invoice === null || $invoice->status !== InvoiceStatus::Open || $invoice->amount_due <= 0 || $method === null) {
                return null;
            }
            $inFlight = Payment::query()->where('invoice_id', $invoice->id)->where('method', 'saved')->where('status', PaymentStatus::Pending)
                ->where('created_at', '>', now()->subMinutes(15))->exists();
            if ($inFlight) {
                return null;
            }
            $gateway = $this->gateways->get($method->gateway);
            $payment = Payment::query()->create([
                'invoice_id' => $invoice->id, 'gateway' => $gateway->name(), 'method' => 'saved', 'status' => PaymentStatus::Pending,
                'amount' => $invoice->amount_due, 'currency' => $invoice->currency,
            ]);

            return [$gateway, $method, $payment, $invoice];
        });
        if ($started === null) {
            return null;
        }
        [$gateway, $method, $payment, $invoice] = $started;

        try {
            $result = $gateway->charge($method->token, $invoice->amount_due, $invoice->currency, $payment->id);
        } catch (GatewayUnavailable $e) {
            report($e);
            $this->settle($payment->id, false, null, null, 'gateway-unavailable', mb_substr($e->getMessage(), 0, 255));

            return false;
        }
        $this->settle($payment->id, $result->paid, $result->reference, null, $result->failureCode, $result->failureMessage);

        return $result->paid;
    }

    public function fromEvent(GatewayEvent $event): void
    {
        $this->settle($event->paymentId, $event->paid, $event->reference, $event->savedMethod, $event->failureCode, $event->failureMessage,
            $event->amount, $event->currency);
    }

    /**
     * @param  int|null  $amount  what the gateway says it collected (piastres), when it says
     * @param  string|null  $currency  in what currency, when it says
     */
    public function settle(string $paymentId, bool $paid, ?string $reference, ?Contracts\SavedMethod $saved, ?string $failureCode, ?string $failureMessage,
        ?int $amount = null, ?string $currency = null): void
    {
        // null: nothing changed; 'paid'; 'failed' (an automatic charge: the owners are told); 'declined' (at a checkout
        // the seller is looking at: no email)
        $outcome = DB::transaction(function () use ($paymentId, $paid, $reference, $saved, $failureCode, $failureMessage, $amount, $currency): ?string {
            $this->subscriptions->lock();
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->first();
            // unknown, or settled already: a replayed webhook changes nothing; only a success after a decline counts
            if ($payment === null || ! ($payment->status === PaymentStatus::Pending || ($paid && $payment->status === PaymentStatus::Failed))) {
                return null;
            }
            if ($paid && (($amount !== null && $amount !== $payment->amount) || ($currency !== null && strtoupper($currency) !== $payment->currency))) {
                report(new \RuntimeException("Payment {$payment->id}: the gateway reported {$amount} {$currency}, the payment is {$payment->amount} {$payment->currency}; not taken as paid."));
                $paid = false;
                $failureCode = 'amount_mismatch';
                $failureMessage = 'The amount paid does not match the invoice.';
                if ($payment->status !== PaymentStatus::Pending) {
                    return null;
                }
            }
            $payment->forceFill([
                'status' => $paid ? PaymentStatus::Paid : PaymentStatus::Failed,
                'reference' => $reference ?? $payment->reference,
                'failure_code' => $paid ? null : mb_substr((string) ($failureCode ?? 'failed'), 0, 64),
                'failure_message' => $paid ? null : ($failureMessage !== null ? mb_substr($failureMessage, 0, 255) : null),
                'completed_at' => now(),
            ])->save();

            $invoice = Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->first();
            if ($invoice === null) {
                return null;
            }
            if ($paid) {
                if ($saved !== null) {
                    PaymentMethod::query()->where('is_default', true)->update(['is_default' => false]);
                    PaymentMethod::query()->create(['gateway' => $payment->gateway, 'token' => $saved->token, 'brand' => $saved->brand,
                        'last4' => $saved->last4, 'expires' => $saved->expires, 'is_default' => true]);
                }
                if ($invoice->status !== InvoiceStatus::Open) {
                    // paid twice (two checkouts, a checkout and a charge, credit meanwhile) or after it was voided: the
                    // money becomes credit and pays what is open; staff can refund it from the credit history
                    report(new \RuntimeException("Payment {$payment->id} was paid for invoice {$invoice->number}, which is {$invoice->status->value}: kept as credit."));
                    $this->credits->grant($payment->amount, $payment->currency, "Payment for invoice {$invoice->number}, which was already {$invoice->status->value}", null, $invoice->id);
                    foreach ($this->invoices->applyCreditToOpen() as $settled) {
                        $this->subscriptions->invoicePaid($settled);
                    }

                    return null;
                }
                // credit that came while the payer was at the checkout (another payment, HQ) has paid a part of it already
                $over = $payment->amount - $invoice->amount_due;
                $this->invoices->markPaid($invoice);
                $this->subscriptions->invoicePaid($invoice);
                if ($over > 0) {
                    $this->credits->grant($over, $payment->currency, "Paid over what was left on invoice {$invoice->number}", null, $invoice->id);
                    foreach ($this->invoices->applyCreditToOpen() as $settled) {
                        $this->subscriptions->invoicePaid($settled);
                    }
                }

                return 'paid';
            }
            if ($invoice->status === InvoiceStatus::Open) {
                $this->subscriptions->paymentFailed($invoice);

                return $payment->method === 'saved' ? 'failed' : 'declined';
            }

            return null;
        });

        if ($outcome === 'paid' || $outcome === 'failed') {
            try {
                $payment = Payment::query()->find($paymentId);
                $invoice = $payment === null ? null : Invoice::query()->find($payment->invoice_id);
                if ($payment !== null && $invoice !== null) {
                    $sub = $this->subscriptions->current();
                    // the card that was charged, when it is known: the saved one, or the one just saved
                    $method = $payment->method === 'saved' || $saved !== null ? PaymentMethod::query()->where('is_default', true)->first() : null;
                    // "declined" is said only of a card a bank turned down, not when the gateway didn't answer
                    $refused = $outcome === 'paid' || ! in_array($payment->failure_code, ['gateway-unavailable', 'amount_mismatch'], true);
                    $data = [...$this->invoices->forMail($invoice), 'card' => $refused ? (string) $method?->last4 : ''];
                    if ($outcome === 'paid') {
                        // the term that is running, for an invoice that pays one
                        $term = $sub !== null && $sub->status === SubscriptionStatus::Active && in_array($invoice->kind, [InvoiceKind::Start, InvoiceKind::Subscription], true);
                        $this->notifier->tell($invoice->workspace_id, 'payment_received', [...$data, 'amount_minor' => $payment->amount,
                            'amount' => Money::format($payment->amount, $payment->currency),
                            'next' => $term ? $sub->term_ends_at->toIso8601String() : '', 'renews' => $sub !== null && $sub->cancel_at_period_end ? 0 : 1]);
                    } else {
                        // only a day still to come: past it, or for a plan being chosen again, "nothing has stopped" isn't true
                        $grace = $sub?->past_due_since?->addDays((int) config('billing.dunning.grace_days', 7));
                        $this->notifier->tell($invoice->workspace_id, 'payment_failed', [...$data,
                            'retry' => (string) $sub?->next_retry_at?->toIso8601String(),
                            'grace_ends' => $grace?->isFuture() === true ? $grace->toDateString() : '']);
                    }
                }
            } catch (Throwable $e) {
                report($e); // the payment is settled; an email that can't be queued must not undo that
            }
        }
    }
}
