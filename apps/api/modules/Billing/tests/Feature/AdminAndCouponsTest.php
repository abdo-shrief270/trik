<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/* Trik HQ billing (staff, step-up, audited) and partner codes (#292). */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'sanctum.expiration' => null]);
    $this->finance = paUser(PlatformRole::Finance);
    $this->hq = paSignIn($this->finance);
    $this->seller = ownerWithWorkspace('Coupon Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
});

function couponCreate(array $hq, array $body): TestResponse
{
    return paAs($hq)->postJson('/v1/admin/billing/coupons', ['reason' => 'partner deal', ...$body]);
}

function billingAuditActions(): array
{
    return Catalog::table('platform_audit_events')->orderBy('at')->pluck('action')->all();
}

it('takes a partner code off the plan price for as many invoices as it says, once per workspace, up to its uses', function (): void {
    couponCreate($this->hq, ['code' => 'nile50', 'kind' => 'percent', 'value' => 50, 'duration' => 'repeating', 'duration_months' => 2, 'max_uses' => 1, 'partner' => 'Nile Agency'])
        ->assertCreated()->assertJsonPath('data.code', 'NILE50')->assertJsonPath('data.used_count', 0);
    couponCreate($this->hq, ['code' => 'NILE50', 'kind' => 'fixed', 'value' => 100, 'duration' => 'once'])->assertUnprocessable();

    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => ' nile50 ', 'start_now' => true])->assertOk()->json('data');
    expect($r['invoice'])->toMatchArray(['subtotal' => 49_900, 'discount' => 24_950, 'total' => 24_950])
        ->and($r['subscription']['coupon'])->toBe(['code' => 'NILE50', 'kind' => 'percent', 'value' => 50, 'invoices_left' => 1, 'currency' => null]);
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();

    $this->travel(1)->months();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['discount' => 24_950, 'total' => 24_950]);
    $this->travel(1)->months();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['discount' => 0, 'total' => 49_900])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.coupon'))->toBeNull();

    $other = ownerWithWorkspace('Second');
    billPost($other['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'NILE50'])
        ->assertUnprocessable()->assertJsonPath('code', 'coupon-invalid')->assertJsonPath('reason', 'used_up');
    billPost($other['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'NOPE'])->assertJsonPath('reason', 'unknown');
});

it('keeps a once code for the bill when the checkout it was typed at is left', function (bool $again): void {
    couponCreate($this->hq, ['code' => 'HALF', 'kind' => 'percent', 'value' => 50, 'duration' => 'once'])->assertCreated();
    $choose = fn () => billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'half', 'start_now' => true])->assertOk()->json('data');
    $left = $choose();
    if ($again) { // back to the page, the same code typed again
        $left = $choose();
        expect($left['invoice'])->toMatchArray(['discount' => 24_950, 'total' => 24_950]);
    }
    $this->travel(14)->days();
    $this->travel(1)->minutes();
    billCycle($this->ws);
    $bills = array_values(array_filter(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data'), fn (array $i): bool => $i['status'] !== 'void'));
    expect($bills)->toHaveCount(1)->and($bills[0])->toMatchArray(['kind' => 'subscription', 'plan' => 'starter', 'discount' => 24_950, 'total' => 24_950]);
    // used once: the next one is at the full price
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.coupon'))->toBeNull();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'coupon' => 'HALF'])->assertStatus(409); // past due: nothing to choose
})->with(['left once' => [false], 'came back and left again' => [true]]);

it('does not carry a code to a plan it is not for', function (): void {
    couponCreate($this->hq, ['code' => 'STARTERS', 'kind' => 'percent', 'value' => 50, 'duration' => 'once', 'plans' => ['starter']])->assertCreated();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'STARTERS', 'start_now' => true])->assertOk();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'start_now' => true])->assertOk()->assertJsonPath('data.invoice.discount', 0);
});

it('refuses expired, stopped, wrong-plan and reused codes', function (): void {
    couponCreate($this->hq, ['code' => 'SOON', 'kind' => 'fixed', 'value' => 1000, 'duration' => 'once', 'expires_at' => now()->addDay()->toIso8601String()])->assertCreated();
    $pro = couponCreate($this->hq, ['code' => 'PROONLY', 'kind' => 'percent', 'value' => 10, 'duration' => 'forever', 'plans' => ['pro']])->assertCreated()->json('data');
    couponCreate($this->hq, ['code' => 'BAD', 'kind' => 'percent', 'value' => 101, 'duration' => 'once'])->assertUnprocessable();
    couponCreate($this->hq, ['code' => 'BAD2', 'kind' => 'percent', 'value' => 10, 'duration' => 'once', 'plans' => ['gold']])->assertUnprocessable();

    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'PROONLY'])->assertJsonPath('reason', 'not_for_plan');
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'coupon' => 'PROONLY'])->assertOk()->assertJsonPath('data.subscription.coupon.invoices_left', null);
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'coupon' => 'PROONLY'])->assertJsonPath('reason', 'already_used');
    $this->travel(2)->days();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'coupon' => 'SOON'])->assertJsonPath('reason', 'expired');

    $this->hq = paSignIn($this->finance); // admin sessions last 8 hours
    paAs($this->hq)->postJson("/v1/admin/billing/coupons/{$pro['id']}/deactivate", ['reason' => 'deal over'])->assertOk()->assertJsonPath('data.active', false);
    $other = ownerWithWorkspace('Third');
    billPost($other['headers'], '/v1/billing/subscription', ['plan' => 'pro', 'coupon' => 'PROONLY'])->assertJsonPath('reason', 'unknown');
    expect(paAs($this->hq)->getJson('/v1/admin/billing/coupons')->assertOk()->json('data'))->toHaveCount(2);
});

it('shows a workspace\'s billing in HQ, and extends a trial, grants credit and applies a code with an audit trail', function (): void {
    $view = paAs($this->hq)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->assertOk()->json('data');
    expect($view['subscription']['status'])->toBe('trialing')->and($view['invoices'])->toBe([])->and($view['credit']['balance'])->toBe(0);

    paAs($this->hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/trial", ['days' => 7, 'reason' => 'setup help'])->assertOk()
        ->assertJsonPath('data.subscription.trial.days_left', 21);

    // a trial that ended without a plan is reopened
    $this->travel(22)->days();
    billCycle($this->ws);
    expect(app(BillingGate::class)->restriction($this->ws))->toBe('trial_ended');
    $hq = paSignIn($this->finance); // a fresh code (step-up)
    paAs($hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/trial", ['days' => 5, 'reason' => 'second chance'])->assertOk()
        ->assertJsonPath('data.subscription.status', 'trialing')->assertJsonPath('data.subscription.trial.days_left', 5);
    expect(app(BillingGate::class)->restriction($this->ws))->toBeNull();

    // an open invoice is paid from credit first
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    paAs($hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 60_000, 'reason' => 'outage compensation'])->assertOk()
        ->assertJsonPath('data.credit.balance', 10_100)->assertJsonPath('data.invoices.0.status', 'paid')->assertJsonPath('data.invoices.0.credit_applied', 49_900);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('active');

    couponCreate($hq, ['code' => 'SORRY', 'kind' => 'fixed', 'value' => 5_000, 'duration' => 'once'])->assertCreated();
    paAs($hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/coupon", ['code' => 'sorry', 'reason' => 'apology'])->assertOk()
        ->assertJsonPath('data.subscription.coupon.code', 'SORRY');
    paAs($hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/trial", ['days' => 5, 'reason' => 'nope'])->assertConflict()->assertJsonPath('code', 'not-in-trial');

    // the next invoice: plan − code − the remaining credit
    $this->travel(1)->months();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['discount' => 5_000, 'total' => 44_900, 'credit_applied' => 10_100, 'amount_due' => 34_800]);

    expect(billingAuditActions())->toContain('billing.trial_extended', 'billing.credit_granted', 'billing.coupon_created', 'billing.coupon_applied');
    $credit = Catalog::table('platform_audit_events')->where('action', 'billing.credit_granted')->sole();
    expect($credit->workspace_id)->toBe($this->ws)->and($credit->reason)->toBe('outage compensation')->and($credit->staff_user_id)->toBe($this->finance['user']->id);
});

it('keeps HQ billing to staff with the right permission and a fresh code', function (): void {
    $support = paSignIn(paUser(PlatformRole::Support));
    paAs($support)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->assertOk(); // viewing workspaces
    paAs($support)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 100, 'reason' => 'x x x'])->assertForbidden();
    paAs($support)->getJson('/v1/admin/billing/coupons')->assertForbidden();
    couponCreate($support, ['code' => 'X1X', 'kind' => 'fixed', 'value' => 1, 'duration' => 'once'])->assertForbidden();

    // sellers' tokens and strangers see nothing
    inboxAs($this->h)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->assertNotFound();
    paAs($this->hq)->getJson('/v1/admin/workspaces/'.Str::uuid().'/billing')->assertNotFound();

    $this->travel(11)->minutes();
    paAs($this->hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 100, 'reason' => 'x x x'])
        ->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    paAs($this->hq)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 0, 'reason' => 'x x x'])->assertUnauthorized();
    $fresh = paSignIn($this->finance);
    paAs($fresh)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => '100', 'reason' => 'x x x'])->assertUnprocessable();
    paAs($fresh)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => -5, 'reason' => 'x x x'])->assertUnprocessable();
});

it('grants a credit and extends a trial once per Idempotency-Key', function (): void {
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $body = ['amount' => 60_000, 'reason' => 'outage compensation'];
    $url = "/v1/admin/workspaces/{$this->ws}/billing/credits";
    paAs($this->hq)->withHeaders($key)->postJson($url, $body)->assertOk()->assertHeaderMissing('Idempotent-Replayed');
    paAs($this->hq)->withHeaders($key)->postJson($url, $body)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect(inWs($this->ws, fn () => DB::table('billing_credits')->where('workspace_id', $this->ws)->count()))->toBe(1);
    paAs($this->hq)->withHeaders($key)->postJson($url, [...$body, 'amount' => 70_000])->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');

    $trial = "/v1/admin/workspaces/{$this->ws}/billing/trial";
    $first = paAs($this->hq)->withHeaders($key)->postJson($trial, ['days' => 7, 'reason' => 'setup help'])->assertOk()->json('data.trial_ends_at');
    $again = paAs($this->hq)->withHeaders($key)->postJson($trial, ['days' => 7, 'reason' => 'setup help'])->assertOk()->assertHeader('Idempotent-Replayed', 'true')->json('data.trial_ends_at');
    expect($again)->toBe($first);
});
