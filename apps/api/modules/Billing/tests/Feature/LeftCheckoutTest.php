<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\AdminBilling;
use Modules\Billing\Infrastructure\Models\Coupon;

require_once __DIR__.'/../BillingHelpers.php';

/* A checkout that was left: whatever is paid later, one plan starts, every piastre is used or kept as credit, and a code
 * is used once or can be typed again. */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->seller = ownerWithWorkspace('Hana Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
});

/** @param array<string, mixed> $body */
function lcStart(array $h, string $plan, array $body = []): TestResponse
{
    return billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'start_now' => true, ...$body]);
}

function lcPay(array $h, string $payment): void
{
    billPost($h, "/v1/billing/payments/{$payment}/fake-complete", ['outcome' => 'paid'])->assertOk();
}

/** @return array{paid: int, invoiced: int, credit: int} what came in, what the paid invoices were for, what is left */
function lcMoney(string $ws): array
{
    return inWs($ws, fn (): array => [
        'paid' => (int) DB::table('billing_payments')->where('status', 'paid')->sum('amount'),
        'invoiced' => (int) DB::table('billing_invoices')->where('status', 'paid')->sum('total'),
        'credit' => (int) DB::table('billing_credits')->sum('amount'),
    ]);
}

/** @param array<string, mixed> $more */
function lcCode(string $code, array $more = []): Coupon
{
    return Coupon::query()->create(['code' => $code, 'kind' => 'percent', 'value' => 50, 'duration' => 'once', ...$more]);
}

function lcUses(string $code): int
{
    return (int) Catalog::table('billing_coupons')->where('code', $code)->value('used_count');
}

it('keeps every piastre when both checkouts are paid, in either order', function (string $first, string $second, bool $leftFirst): void {
    $left = lcStart($this->h, $first)->assertOk()->json('data.checkout.payment_id');
    $last = lcStart($this->h, $second)->assertOk()->json('data.checkout.payment_id');
    foreach ($leftFirst ? [$left, $last] : [$last, $left] as $payment) {
        lcPay($this->h, $payment);
        billWebhook(['payment_id' => $payment, 'status' => 'paid'])->assertOk(); // and the webhook again
    }
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    $price = ['starter' => 49_900, 'growth' => 149_900];
    expect($sub['status'])->toBe('active')->and($sub['plan']['key'])->toBe($second)->and($sub['credit_balance'])->toBe($price[$first]);
    expect(lcMoney($this->ws))->toBe(['paid' => 199_800, 'invoiced' => $price[$second], 'credit' => $price[$first]]);
})->with([
    'the left one first, cheaper' => ['starter', 'growth', true],
    'the left one last, cheaper' => ['starter', 'growth', false],
    'the left one first, dearer' => ['growth', 'starter', true],
    'the left one last, dearer' => ['growth', 'starter', false],
]);

it('gives a code back when the plan chosen instead is not one of its plans', function (string $duration, bool $startNow): void {
    lcCode('STARTERS', ['duration' => $duration, 'duration_months' => $duration === 'repeating' ? 3 : null, 'plans' => ['starter'], 'max_uses' => 1]);
    lcStart($this->h, 'starter', ['coupon' => 'STARTERS', 'start_now' => $startNow])->assertOk();
    lcStart($this->h, 'pro')->assertOk()->assertJsonPath('data.invoice.discount', 0)->assertJsonPath('data.subscription.coupon', null);
    expect(lcUses('STARTERS'))->toBe(0);

    // back to the first plan: the code works again, once
    $r = lcStart($this->h, 'starter', ['coupon' => 'STARTERS'])->assertOk()->assertJsonPath('data.invoice.discount', 24_950)->json('data');
    lcPay($this->h, $r['checkout']['payment_id']);
    expect(lcUses('STARTERS'))->toBe(1);
})->with(['once', 'repeating', 'forever'])->with(['left at the checkout' => [true], 'chosen for the end of the trial' => [false]]);

it('gives a code back when another one takes its place before it was used', function (): void {
    lcCode('FIRST');
    lcCode('SECOND', ['value' => 20]);
    lcStart($this->h, 'starter', ['coupon' => 'FIRST'])->assertOk();
    lcStart($this->h, 'starter', ['coupon' => 'SECOND'])->assertOk()->assertJsonPath('data.invoice.discount', 9_980);
    expect([lcUses('FIRST'), lcUses('SECOND')])->toBe([0, 1]);
});

it('gives a replaced code back once: a second time could undo a use somebody took in between', function (): void {
    lcCode('MONTHS', ['duration' => 'repeating', 'duration_months' => 3]);
    lcCode('SECOND', ['value' => 20]);
    lcStart($this->h, 'starter', ['coupon' => 'MONTHS'])->assertOk(); // on the invoice and, for the months left, on the subscription
    $given = 0;
    DB::listen(function ($q) use (&$given): void {
        $given += str_starts_with($q->sql, 'delete from "billing_coupon_redemptions"') ? 1 : 0;
    });
    lcStart($this->h, 'starter', ['coupon' => 'SECOND'])->assertOk();
    expect($given)->toBe(1)->and([lcUses('MONTHS'), lcUses('SECOND')])->toBe([0, 1]);
});

it('never gives back a code a paid invoice used', function (): void {
    lcCode('MONTHS', ['duration' => 'repeating', 'duration_months' => 3, 'plans' => ['starter']]);
    lcPay($this->h, lcStart($this->h, 'starter', ['coupon' => 'MONTHS'])->assertOk()->json('data.checkout.payment_id'));
    billPost($this->h, '/v1/billing/subscription/cancel')->assertOk();
    $this->travel(1)->months();
    billCycle($this->ws);
    lcStart($this->h, 'starter')->assertOk()->assertJsonPath('data.invoice.discount', 24_950);
    lcStart($this->h, 'pro')->assertOk();
    expect(lcUses('MONTHS'))->toBe(1);
});

it('says why a code typed again can\'t be used for the plan chosen now', function (): void {
    lcCode('STARTERS', ['plans' => ['starter']]);
    lcStart($this->h, 'starter', ['coupon' => 'STARTERS'])->assertOk();
    lcStart($this->h, 'pro', ['coupon' => 'starters'])->assertUnprocessable()->assertJsonPath('code', 'coupon-invalid')->assertJsonPath('reason', 'not_for_plan');
    // nothing changed: the first checkout still stands
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.open_invoice.amount_due'))->toBe(24_950)->and(lcUses('STARTERS'))->toBe(1);
});

it('bills the plan of the checkout that was left when HQ reopens the trial', function (): void {
    $this->travel(15)->days();
    billCycle($this->ws);
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'interval' => 'year'])->assertOk()->assertJsonPath('data.subscription.status', 'expired');
    app(AdminBilling::class)->extendTrial($this->ws, 5, 'more time');
    $this->travel(6)->days();
    billCycle($this->ws);
    $open = array_values(array_filter(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data'), fn (array $i): bool => $i['status'] === 'open'));
    expect($open)->toHaveCount(1)->and($open[0])->toMatchArray(['kind' => 'subscription', 'plan' => 'starter', 'interval' => 'year', 'total' => intdiv(49_900 * 12 * 85, 100)]);
});
