<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Application\Credits;
use Modules\Billing\Application\Payments;
use Modules\Billing\Infrastructure\Models\Coupon;
use Modules\Billing\Infrastructure\Models\Subscription;

require_once __DIR__.'/../BillingHelpers.php';

/* Money is never lost or taken twice: credit on void invoices, double payments, late and mismatched webhooks, in-flight
 * charges, and a code's use given back when the plan change fails (#149, #151, #292). */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->seller = ownerWithWorkspace('Salma Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
});

function msCredit(string $ws): int
{
    return inWs($ws, fn (): int => app(Credits::class)->balance('EGP'));
}

function msPaymentsOf(string $ws, string $invoiceId): int
{
    return inWs($ws, fn (): int => DB::table('billing_payments')->where('invoice_id', $invoiceId)->count());
}

it('gives credit used on an invoice back when the invoice is voided', function (): void {
    inWs($this->ws, fn () => app(Credits::class)->grant(10_000, 'EGP', 'goodwill', null));
    $first = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data.invoice');
    expect($first)->toMatchArray(['credit_applied' => 10_000, 'amount_due' => 49_900 - 10_000])->and(msCredit($this->ws))->toBe(0);

    // choosing again voids the unpaid start invoice: its credit is used again on the new one, never lost
    $second = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data.invoice');
    expect($second)->toMatchArray(['credit_applied' => 10_000, 'amount_due' => 39_900])->and(msCredit($this->ws))->toBe(0);
    expect(inboxAs($this->h)->getJson("/v1/billing/invoices/{$first['id']}")->json('data.status'))->toBe('void');
});

it('keeps a second payment of the same invoice as credit that pays the open invoice', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $invoice = $r['invoice']['id'];
    // two checkouts of the same invoice (two tabs), both paid
    $a = $r['checkout']['payment_id'];
    $b = billPost($this->h, "/v1/billing/invoices/{$invoice}/pay")->assertOk()->json('data.payment_id');
    billPost($this->h, "/v1/billing/payments/{$a}/fake-complete", ['outcome' => 'paid'])->assertOk();
    billPost($this->h, "/v1/billing/payments/{$b}/fake-complete", ['outcome' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid');

    expect(msCredit($this->ws))->toBe(49_900);
    expect(inWs($this->ws, fn () => DB::table('billing_credits')->where('amount', '>', 0)->value('invoice_id')))->toBe($invoice);

    // the voided start invoice's checkout, paid late: the credit pays the invoice that is open now
    $this->travel(1)->months();
    billCycle($this->ws); // renewal: no saved method, so it waits open... and the credit pays it at once
    $renewal = collect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data'))->firstWhere('kind', 'subscription');
    expect($renewal)->toMatchArray(['status' => 'paid', 'credit_applied' => 49_900])->and(msCredit($this->ws))->toBe(0);
});

it('takes a success after a decline on the same checkout, never a decline after a success', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $payment = $r['checkout']['payment_id'];
    billWebhook(['payment_id' => $payment, 'status' => 'failed'])->assertOk();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('trialing');
    billWebhook(['payment_id' => $payment, 'status' => 'paid'])->assertOk();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('active');
    billWebhook(['payment_id' => $payment, 'status' => 'failed'])->assertOk();
    billWebhook(['payment_id' => $payment, 'status' => 'paid'])->assertOk(); // a replay
    expect(inboxAs($this->h)->getJson("/v1/billing/invoices/{$r['invoice']['id']}")->json('data.status'))->toBe('paid')
        ->and(msCredit($this->ws))->toBe(0);
});

it('never takes a paid webhook whose amount or currency differs from the payment', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $payment = $r['checkout']['payment_id'];
    billWebhook(['payment_id' => $payment, 'status' => 'paid', 'amount' => 100, 'currency' => 'EGP'])->assertOk();
    expect(inWs($this->ws, fn () => DB::table('billing_payments')->where('id', $payment)->value('failure_code')))->toBe('amount_mismatch');
    expect(inboxAs($this->h)->getJson("/v1/billing/invoices/{$r['invoice']['id']}")->json('data.status'))->toBe('open');

    $other = billPost($this->h, "/v1/billing/invoices/{$r['invoice']['id']}/pay")->assertOk()->json('data.payment_id');
    billWebhook(['payment_id' => $other, 'status' => 'paid', 'amount' => 49_900, 'currency' => 'USD'])->assertOk();
    expect(inboxAs($this->h)->getJson("/v1/billing/invoices/{$r['invoice']['id']}")->json('data.status'))->toBe('open');

    $good = billPost($this->h, "/v1/billing/invoices/{$r['invoice']['id']}/pay")->assertOk()->json('data.payment_id');
    billWebhook(['payment_id' => $good, 'status' => 'paid', 'amount' => 49_900, 'currency' => 'EGP'])->assertOk();
    expect(inboxAs($this->h)->getJson("/v1/billing/invoices/{$r['invoice']['id']}")->json('data.status'))->toBe('paid');
});

it('does not start a second charge of an invoice while one is in flight', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
    $this->travel(1)->months();
    inWs($this->ws, fn () => DB::table('billing_payment_methods')->update(['token' => encrypt('fake_decline_1', false)]));
    billCycle($this->ws); // the renewal's charge is declined: past due
    $open = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.open_invoice.id');
    $before = msPaymentsOf($this->ws, $open);

    // a charge of the same invoice is pending at the gateway (a retry racing it must not start another)
    inWs($this->ws, fn () => DB::table('billing_payments')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'invoice_id' => $open,
        'gateway' => 'fake', 'method' => 'saved', 'status' => 'pending', 'amount' => 49_900, 'currency' => 'EGP', 'created_at' => now(), 'updated_at' => now()]));
    expect(inWs($this->ws, fn () => app(Payments::class)->chargeSaved($open)))->toBeNull()
        ->and(msPaymentsOf($this->ws, $open))->toBe($before + 1);

    // a pending charge older than 15 minutes is stale: the next retry charges again
    $this->travel(16)->minutes();
    expect(inWs($this->ws, fn () => app(Payments::class)->chargeSaved($open)))->toBeFalse()
        ->and(msPaymentsOf($this->ws, $open))->toBe($before + 2);
});

it('gives a code\'s use back when the plan change fails', function (): void {
    $code = ['id' => Coupon::query()->create(['code' => 'ONEUSE', 'kind' => 'percent', 'value' => 50, 'duration' => 'once', 'max_uses' => 1])->id];

    Subscription::saving(function (): void {
        throw new RuntimeException('the shard is down');
    });
    $this->withoutExceptionHandling();
    expect(fn () => billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'oneuse']))->toThrow(RuntimeException::class, 'the shard is down');
    $this->withExceptionHandling();
    Subscription::flushEventListeners();
    expect(Catalog::table('billing_coupons')->where('id', $code['id'])->value('used_count'))->toBe(0)
        ->and(Catalog::table('billing_coupon_redemptions')->where('coupon_id', $code['id'])->count())->toBe(0);

    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'oneuse'])->assertOk()
        ->assertJsonPath('data.subscription.coupon.code', 'ONEUSE');
    expect(Catalog::table('billing_coupons')->where('id', $code['id'])->value('used_count'))->toBe(1);
});
