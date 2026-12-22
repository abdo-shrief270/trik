<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Application\BillingCurrencies;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Application\WorkspaceLocale;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/*
 * VAT follows the invoice's currency, not the declared country (owner decision 2026-12-22, Part of #147): an EGP invoice
 * carries Egyptian VAT (14%) whatever country the workspace declares; SAR, AED and USD invoices carry their own rate
 * (0 until Trik registers there). Starter is 49,900 a month: 14% is 6,986, the total 56,886.
 */

function vcActive(array $h, string $plan, ?string $coupon = null): array
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'start_now' => true, ...($coupon !== null ? ['coupon' => $coupon] : [])])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();

    return $r['invoice'];
}

function vcCountry(string $ws, string $country): void
{
    app(WorkspaceLocale::class)->update($ws, ['country' => $country], null);
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => true, 'sanctum.expiration' => null]);
    $this->hq = paSignIn(paUser(PlatformRole::Owner));
    $this->seller = ownerWithWorkspace('Cairo Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

it('keeps Egyptian VAT on an Egyptian seller\'s EGP invoices unchanged', function (): void {
    expect(vcActive($this->h, 'starter'))->toMatchArray(['currency' => 'EGP', 'subtotal' => 49_900, 'tax_rate_basis_points' => 1400, 'tax' => 6986, 'total' => 56_886]);
});

it('keeps 14% on an EGP-locked workspace that declares Saudi Arabia: proration, overage, renewal and credit', function (): void {
    vcActive($this->h, 'starter'); // paid in EGP: the currency is locked
    vcCountry($this->ws, 'SA');
    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'EGP', 'source' => 'locked']);

    // an upgrade's difference: EGP, so 14% (before: none, the declared country being Saudi Arabia)
    $up = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->json('data.invoice');
    expect($up)->toMatchArray(['kind' => 'proration', 'currency' => 'EGP', 'tax_rate_basis_points' => 1400])
        ->and($up['tax'])->toBe(intdiv(($up['subtotal'] - $up['discount']) * 1400 + 5000, 10_000));

    // EGP credit pays the renewal (with its overage) as issued, VAT included
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    billOrder($this->ws, 'V1');
    billOrder($this->ws, 'V2');
    paAs($this->hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 500_000, 'currency' => 'EGP', 'reason' => 'Goodwill'])->assertOk();
    $this->travel(31)->days();
    billCycle($this->ws);
    $renewal = inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0');
    expect($renewal)->toMatchArray(['kind' => 'subscription', 'currency' => 'EGP', 'tax_rate_basis_points' => 1400, 'status' => 'paid', 'amount_due' => 0])
        ->and(collect($renewal['lines'])->pluck('type')->all())->toContain('overage')
        ->and($renewal['tax'])->toBe(intdiv($renewal['subtotal'] * 1400 + 5000, 10_000))
        ->and($renewal['credit_applied'])->toBe($renewal['total'])->and($renewal['total'])->toBe($renewal['subtotal'] + $renewal['tax']);
});

it('puts VAT on what is left after a code, on an EGP invoice of a workspace in another country', function (): void {
    paAs($this->hq)->postJson('/v1/admin/billing/coupons', ['code' => 'HALF', 'kind' => 'percent', 'value' => 50, 'duration' => 'once', 'reason' => 'partner deal'])->assertCreated();
    vcCountry($this->ws, 'AE');
    paAs($this->hq)->putJson("/v1/admin/workspaces/{$this->ws}/billing/currency", ['currency' => 'EGP', 'reason' => 'Billed from Cairo'])->assertOk();

    // 49,900 less half is 24,950; 14% of it is 3,493
    expect(vcActive($this->h, 'starter', 'HALF'))->toMatchArray(['currency' => 'EGP', 'subtotal' => 49_900, 'discount' => 24_950, 'tax_rate_basis_points' => 1400, 'tax' => 3493, 'total' => 28_443]);
});

it('puts no VAT on SAR or USD invoices, even for an Egyptian workspace', function (): void {
    foreach (['starter' => ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50], 'USD' => ['monthly_price' => 1_900, 'overage_price' => 5]]] as $plan => $prices) {
        paAs($this->hq)->patchJson("/v1/admin/billing/plans/{$plan}", ['prices' => $prices, 'reason' => 'Gulf launch prices'])->assertOk();
    }
    // an Egyptian workspace that Trik HQ bills in SAR
    paAs($this->hq)->putJson("/v1/admin/workspaces/{$this->ws}/billing/currency", ['currency' => 'SAR', 'reason' => 'Billed from Riyadh'])->assertOk();
    expect(vcActive($this->h, 'starter'))->toMatchArray(['currency' => 'SAR', 'tax_rate_basis_points' => 0, 'tax' => 0, 'total' => 12_900]);

    $usd = ownerWithWorkspace('Dubai Store');
    vcCountry($usd['workspace'], 'AE');
    paAs($this->hq)->putJson("/v1/admin/workspaces/{$usd['workspace']}/billing/currency", ['currency' => 'USD', 'reason' => 'Billed in dollars'])->assertOk();
    expect(vcActive($usd['headers'], 'starter'))->toMatchArray(['currency' => 'USD', 'tax_rate_basis_points' => 0, 'tax' => 0, 'total' => 1_900]);
});
