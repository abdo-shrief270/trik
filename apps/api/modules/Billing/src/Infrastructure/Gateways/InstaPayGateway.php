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
 * InstaPay has no merchant API: an IPA (payment address) is shown on the invoice and the transfer is confirmed by staff, or through a bank or aggregator API if one is chosen. Until then this gateway cannot charge or send webhooks.
 * Every call refuses: choosing `instapay` in BILLING_GATEWAY fails loudly instead of pretending to collect money.
 */
final class InstaPayGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'instapay';
    }

    public function checkout(CheckoutRequest $request): Checkout
    {
        throw new GatewayUnavailable('InstaPay is not configured yet.');
    }

    public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult
    {
        throw new GatewayUnavailable('InstaPay is not configured yet.');
    }

    public function webhook(Request $request): GatewayEvent
    {
        throw new InvalidWebhook('InstaPay is not configured yet.');
    }
}
