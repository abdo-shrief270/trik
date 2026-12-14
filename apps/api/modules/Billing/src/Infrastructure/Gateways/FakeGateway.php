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
use Modules\Billing\Application\Contracts\SavedMethod;

/**
 * A gateway that moves no money (#149), for local work, tests and demos. Refused in production: every call throws.
 *
 * - checkout: a page in the web app (`/settings/billing/fake-checkout?payment=…`) where "Pay" or "Fail" calls
 *   `POST /v1/billing/payments/{id}/fake-complete`;
 * - charge: a token starting with `fake_decline` is declined, any other is paid;
 * - webhook: `{"payment_id", "status": "paid"|"failed", "save_method"?, "failure_code"?, "amount"?, "currency"?}` signed with
 *   `X-Fake-Signature: hex(hmac_sha256(body, secret))`, the secret being `billing.gateways.fake.secret` (or one derived
 *   from APP_KEY).
 */
final class FakeGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'fake';
    }

    public static function usable(): bool
    {
        return ! app()->environment('production');
    }

    public function checkout(CheckoutRequest $request): Checkout
    {
        $this->guard();

        return new Checkout('fake_'.$request->paymentId,
            rtrim((string) config('app.frontend_url', config('app.url')), '/').'/settings/billing/fake-checkout?payment='.$request->paymentId);
    }

    public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult
    {
        $this->guard();
        if (str_starts_with($token, 'fake_decline')) {
            return new ChargeResult(false, 'fake_'.$paymentId, 'card_declined', 'The card was declined.');
        }

        return new ChargeResult(true, 'fake_'.$paymentId);
    }

    public function webhook(Request $request): GatewayEvent
    {
        $this->guard();
        $body = $request->getContent();
        $signature = (string) $request->header('X-Fake-Signature', '');
        if ($signature === '' || ! hash_equals(self::sign($body), $signature)) {
            throw new InvalidWebhook('Bad signature.');
        }
        $data = json_decode($body, true);
        if (! is_array($data) || ! is_string($data['payment_id'] ?? null) || ! in_array($data['status'] ?? null, ['paid', 'failed'], true)) {
            throw new InvalidWebhook('Unreadable body.');
        }

        $event = self::event($data['payment_id'], $data['status'] === 'paid', ($data['save_method'] ?? false) === true,
            is_string($data['failure_code'] ?? null) ? $data['failure_code'] : null);

        // like a real gateway's, the body may say what was collected (checked against the payment when it does)
        return new GatewayEvent($event->paymentId, $event->paid, $event->reference, $event->savedMethod, $event->failureCode, $event->failureMessage,
            is_int($data['amount'] ?? null) ? $data['amount'] : null, is_string($data['currency'] ?? null) ? $data['currency'] : null);
    }

    /** The event the fake checkout page produces (also what its webhook carries). */
    public static function event(string $paymentId, bool $paid, bool $saveMethod, ?string $failureCode = null): GatewayEvent
    {
        return new GatewayEvent($paymentId, $paid, 'fake_'.$paymentId,
            $paid && $saveMethod ? new SavedMethod('fake_ok_'.substr(hash('sha256', $paymentId), 0, 16), 'visa', '4242', '12/30') : null,
            $paid ? null : ($failureCode ?? 'card_declined'), $paid ? null : 'The fake gateway declined the payment.');
    }

    public static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, self::secret());
    }

    private static function secret(): string
    {
        $secret = (string) config('billing.gateways.fake.secret', '');

        return $secret !== '' ? $secret : hash_hmac('sha256', 'billing-fake-gateway', (string) config('app.key'));
    }

    private function guard(): void
    {
        if (! self::usable()) {
            throw new GatewayUnavailable('The fake payment gateway is refused in production.');
        }
    }
}
