<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\Contracts\CheckoutRequest;
use Modules\Billing\Application\Contracts\GatewayEvent;
use Modules\Billing\Application\Contracts\GatewayUnavailable;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\Money;
use Modules\Billing\Domain\PaymentStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Payment;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Throwable;

/**
 * Collecting invoices through the gateway (#149), inside the workspace:
 *  - checkout(): a hosted page for an open invoice (the seller pays now; the payer may save the method);
 *  - chargeSaved(): the default saved method, server to server (renewals and retries, from ChargeInvoice);
 *  - settle(): the outcome, from a webhook or a charge. Idempotent: a payment settles once, a replayed webhook is a
 *    no-op. Paid: the invoice is paid and the subscription catches up (Subscriptions::invoicePaid). Failed: dunning
 *    starts (Subscriptions::paymentFailed).
 * The gateway is called outside any transaction; rows are locked only to settle.
 */
final class Payments
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly Subscriptions $subscriptions,
        private readonly BillingNotifier $notifier,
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
        $payment->forceFill(['reference' => $checkout->reference, 'checkout_url' => $checkout->url])->save();

        return ['payment_id' => $payment->id, 'gateway' => $gateway->name(), 'url' => $checkout->url];
    }

    /** Charges the default saved method for an open invoice. @return bool|null paid, failed, or null (nothing to charge) */
    public function chargeSaved(string $invoiceId): ?bool
    {
        $invoice = Invoice::query()->find($invoiceId);
        $method = PaymentMethod::query()->orderByDesc('is_default')->orderByDesc('created_at')->first();
        if ($invoice === null || $invoice->status !== InvoiceStatus::Open || $invoice->amount_due <= 0 || $method === null) {
            return null;
        }
        $gateway = $this->gateways->get($method->gateway);
        $payment = Payment::query()->create([
            'invoice_id' => $invoice->id, 'gateway' => $gateway->name(), 'method' => 'saved', 'status' => PaymentStatus::Pending,
            'amount' => $invoice->amount_due, 'currency' => $invoice->currency,
        ]);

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
        $this->settle($event->paymentId, $event->paid, $event->reference, $event->savedMethod, $event->failureCode, $event->failureMessage);
    }

    public function settle(string $paymentId, bool $paid, ?string $reference, ?Contracts\SavedMethod $saved, ?string $failureCode, ?string $failureMessage): void
    {
        // null: nothing changed; 'paid'; 'failed' (an automatic charge: the owners are told); 'declined' (at a checkout
        // the seller is looking at: no email)
        $outcome = DB::transaction(function () use ($paymentId, $paid, $reference, $saved, $failureCode, $failureMessage): ?string {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->first();
            if ($payment === null || $payment->status !== PaymentStatus::Pending) {
                return null; // unknown or settled already: a replayed webhook changes nothing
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
                    report(new \RuntimeException("Payment {$payment->id} was paid for invoice {$invoice->number}, which is {$invoice->status->value}: refund or credit it."));

                    return null;
                }
                $invoice->forceFill(['status' => InvoiceStatus::Paid, 'paid_at' => now()])->save();
                $this->subscriptions->invoicePaid($invoice);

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
                $invoice = Invoice::query()->whereKey(Payment::query()->whereKey($paymentId)->value('invoice_id'))->first();
                if ($invoice !== null) {
                    $grace = $this->subscriptions->current()?->past_due_since?->addDays((int) config('billing.dunning.grace_days', 7))->toDateString() ?? '';
                    $this->notifier->tell($invoice->workspace_id, $outcome === 'paid' ? 'payment_received' : 'payment_failed', [
                        'number' => $invoice->number, 'amount' => Money::format($invoice->total, $invoice->currency), 'grace_ends' => $grace,
                    ]);
                }
            } catch (Throwable $e) {
                report($e); // the payment is settled; an email that can't be queued must not undo that
            }
        }
    }
}
