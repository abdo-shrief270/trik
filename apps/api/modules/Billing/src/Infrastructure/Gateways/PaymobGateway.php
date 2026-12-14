<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Gateways;

use Illuminate\Http\Request;
use Modules\Billing\Application\Contracts\ChargeResult;
use Modules\Billing\Application\Contracts\Checkout;
use Modules\Billing\Application\Contracts\CheckoutRequest;
use Modules\Billing\Application\Contracts\GatewayEvent;
use Modules\Billing\Application\Contracts\GatewayUnavailable;
use Modules\Billing\Application\Contracts\InvalidWebhook;
use Modules\Billing\Application\Contracts\PaymentGateway;

/**
 * A stub until Trik has a merchant account (#149, EXT). What it will need:
 * Cards and mobile wallets (Paymob Accept): an integration id per method, the API key and the HMAC secret; a hosted iframe or Unified Checkout for checkout, a saved card token for charges, the transaction-processed callback (HMAC over the documented fields) for webhooks.
 * Every call refuses: choosing `paymob` in BILLING_GATEWAY fails loudly instead of pretending to collect money.
 */
final class PaymobGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'paymob';
    }

    public function checkout(CheckoutRequest $request): Checkout
    {
        throw new GatewayUnavailable('Paymob is not configured yet.');
    }

    public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult
    {
        throw new GatewayUnavailable('Paymob is not configured yet.');
    }

    public function webhook(Request $request): GatewayEvent
    {
        throw new InvalidWebhook('Paymob is not configured yet.');
    }
}
