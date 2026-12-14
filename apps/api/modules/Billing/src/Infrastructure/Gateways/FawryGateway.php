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
 * Fawry Pay: the merchant code and security key; FawryPay reference numbers paid at outlets or in the app, card tokens for charges, the server notification V2 (SHA-256 signature) for webhooks.
 * Every call refuses: choosing `fawry` in BILLING_GATEWAY fails loudly instead of pretending to collect money.
 */
final class FawryGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'fawry';
    }

    public function checkout(CheckoutRequest $request): Checkout
    {
        throw new GatewayUnavailable('Fawry is not configured yet.');
    }

    public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult
    {
        throw new GatewayUnavailable('Fawry is not configured yet.');
    }

    public function webhook(Request $request): GatewayEvent
    {
        throw new InvalidWebhook('Fawry is not configured yet.');
    }
}
