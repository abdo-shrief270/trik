<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Modules\Billing\Application\Contracts\ChargeResult;
use Modules\Billing\Application\Contracts\Checkout;
use Modules\Billing\Application\Contracts\CheckoutRequest;
use Modules\Billing\Application\Contracts\GatewayEvent;
use Modules\Billing\Application\Contracts\InvalidWebhook;
use Modules\Billing\Application\Contracts\PaymentGateway;
use Modules\Billing\Application\Gateways;
use Modules\Billing\Infrastructure\Gateways\PaymobGateway;

require_once __DIR__.'/../BillingHelpers.php';

/* Review follow-ups 2026-12-22: checkout pages only on the gateway's allow-listed hosts; the billing webhook is throttled. */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->seller = ownerWithWorkspace('Checkout Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
});

/** A gateway (bound as Paymob) whose checkout answers $url. */
function gatewayAnswering(string $url): void
{
    config(['billing.gateway' => 'paymob', 'billing.checkout_hosts.paymob' => ['accept.paymob.com']]);
    app()->instance(PaymobGateway::class, new class($url) implements PaymentGateway
    {
        public function __construct(private readonly string $url) {}

        public function name(): string
        {
            return 'paymob';
        }

        public function checkout(CheckoutRequest $request): Checkout
        {
            return new Checkout('ref-'.$request->paymentId, $this->url);
        }

        public function charge(string $token, int $amount, string $currency, string $paymentId): ChargeResult
        {
            throw new RuntimeException('not used');
        }

        public function webhook(Request $request): GatewayEvent
        {
            throw new InvalidWebhook('not used');
        }
    });
}

it('allows checkout pages only on the gateway\'s listed hosts, over https', function (): void {
    config(['billing.checkout_hosts.paymob' => ['accept.paymob.com'], 'billing.checkout_hosts.instapay' => [], 'app.frontend_url' => 'http://localhost:3000']);

    expect(Gateways::checkoutUrlAllowed('paymob', 'https://accept.paymob.com/api/acceptance/iframes/1?payment_token=x'))->toBeTrue()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://ACCEPT.paymob.com/x'))->toBeTrue()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'http://accept.paymob.com/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://accept.paymob.com.evil.example/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://evil.example/accept.paymob.com'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://accept.paymob.com@evil.example/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://user:pw@accept.paymob.com/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'https://accept.paymob.com:8443/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', 'javascript:alert(1)'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', '/settings/billing'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('paymob', '//accept.paymob.com/x'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('instapay', 'https://accept.paymob.com/x'))->toBeFalse() // an empty list allows nothing
        ->and(Gateways::checkoutUrlAllowed('unknown', 'https://accept.paymob.com/x'))->toBeFalse()
        // the fake gateway's page is the web app's own
        ->and(Gateways::checkoutUrlAllowed('fake', 'http://localhost:3000/settings/billing/fake-checkout?payment=1'))->toBeTrue()
        ->and(Gateways::checkoutUrlAllowed('fake', 'http://localhost:4000/settings/billing/fake-checkout'))->toBeFalse()
        ->and(Gateways::checkoutUrlAllowed('fake', 'https://evil.example/settings/billing/fake-checkout'))->toBeFalse();
});

it('refuses a checkout page off the allow-list: 503, the payment failed with the reason, no URL stored', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    expect($r['checkout']['url'])->toStartWith('http://localhost:3000/'); // the fake gateway's own page passes

    gatewayAnswering('https://accept.paymob.com.evil.example/pay');
    billPost($this->h, "/v1/billing/invoices/{$r['invoice']['id']}/pay")->assertStatus(503)->assertJsonPath('code', 'gateway-unavailable');
    $payment = inWs($this->ws, fn () => DB::table('billing_payments')->where('gateway', 'paymob')->first());
    expect($payment->status)->toBe('failed')->and($payment->failure_code)->toBe('checkout-url-rejected')->and($payment->checkout_url)->toBeNull();

    gatewayAnswering('https://accept.paymob.com/api/acceptance/iframes/1');
    billPost($this->h, "/v1/billing/invoices/{$r['invoice']['id']}/pay")->assertOk()
        ->assertJsonPath('data.url', 'https://accept.paymob.com/api/acceptance/iframes/1')->assertJsonPath('data.gateway', 'paymob');
});

it('throttles the billing webhook like the other payment webhooks', function (): void {
    $route = Route::getRoutes()->getByName('webhooks.billing');
    expect($route)->not->toBeNull()->and($route->gatherMiddleware())->toContain('throttle:600,1');
});
