<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Contracts;

use Illuminate\Http\Request;

/**
 * A payment gateway (#149): a hosted checkout, a charge of a saved method, and its webhook. FakeGateway works in local,
 * testing and demo environments (never production); Paymob, Fawry and InstaPay are stubs until Trik has merchant
 * accounts (modules/Billing/README.md says what each needs).
 *
 * The payment's id (ours) travels to the gateway as its merchant reference and comes back in the webhook, so the
 * webhook finds the payment (and its workspace) without trusting anything else in the body.
 */
interface PaymentGateway
{
    public function name(): string;

    /** A hosted payment page for one payment. @throws GatewayUnavailable */
    public function checkout(CheckoutRequest $request): Checkout;

    /** Charges a saved method now, server to server. @throws GatewayUnavailable */
    public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult;

    /** Verifies the webhook's signature and reads it, with the amount and currency collected (a real gateway must fill them). @throws InvalidWebhook */
    public function webhook(Request $request): GatewayEvent;
}
