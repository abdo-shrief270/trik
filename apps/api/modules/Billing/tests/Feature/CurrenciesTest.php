<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\Credits;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\OrganizationBilling;
use Modules\Billing\Application\Plans;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\Plan;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\RecordOrder;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/*
 * Gulf-ready billing (#147, owner decisions 2026-12-18): plan prices per currency (EGP, SAR, AED, USD) set in Trik HQ, a
 * workspace billed in its country's currency (USD where plans can't be priced in it; HQ can override it), invoices, credit and codes in the
 * subscription's currency, and the overage setting (allow, cap at N, block new confirmations).
 */

/** Sets a plan's prices in HQ (owner staff). */
function curPrices(array $hq, string $plan, array $prices): TestResponse
{
    return paAs($hq)->patchJson("/v1/admin/billing/plans/{$plan}", ['prices' => $prices, 'reason' => 'Gulf launch prices']);
}

/** The workspace's country (#147, 2026-12-18: the country decides the billing currency until the workspace pays). */
function curCountry(string $ws, string $country): void
{
    app(WorkspaceLocale::class)->update($ws, ['country' => $country], null);
}

/** Trik HQ's override of the billing currency (owner staff): what moves a workspace that already pays. */
function curOverride(array $hq, string $ws, ?string $currency): TestResponse
{
    return paAs($hq)->putJson("/v1/admin/workspaces/{$ws}/billing/currency", ['currency' => $currency, 'reason' => 'Moved to the Gulf']);
}

function curActive(array $h, string $plan): array
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'start_now' => true])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();

    return $r;
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
    $this->seller = ownerWithWorkspace('Riyadh Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

it('reads a copy of the terms taken before currencies as EGP, and prices a plan only in the currencies it is sold in', function (): void {
    $old = Plan::fromArray(['key' => 'starter', 'name_en' => 'Starter', 'monthly_price' => 49_900, 'included_orders' => 300, 'overage_price' => 150]);
    expect($old->currency)->toBe('EGP')->and($old->terms()['currency'])->toBe('EGP');

    $plan = Plan::fromArray(['key' => 'starter', 'monthly_price' => 49_900, 'overage_price' => 150], prices: [
        'EGP' => ['monthly_price' => 49_900, 'overage_price' => 150], 'SAR' => ['monthly_price' => 12_900, 'overage_price' => 50],
    ]);
    expect($plan->in('SAR'))->toMatchArray(['currency' => 'SAR', 'monthlyPrice' => 12_900, 'overagePrice' => 50])
        ->and($plan->in('SAR')?->price(Interval::Year))->toBe(intdiv(12_900 * 12 * 100, 100))
        ->and($plan->in('USD'))->toBeNull()
        ->and($plan->currencies())->toBe(['EGP', 'SAR']);
});

it('sets prices per currency in HQ, audited, with EGP kept on the plan row and never removed', function (): void {
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50], 'USD' => ['monthly_price' => 3_500, 'overage_price' => 15]])
        ->assertOk()->assertJsonPath('data.prices.SAR.monthly_price', 12_900)->assertJsonPath('data.prices.USD.overage_price', 15)
        ->assertJsonPath('data.prices.EGP.monthly_price', 49_900)->assertJsonPath('data.version', 2)->assertJsonPath('data.currency', 'EGP');
    $audit = Catalog::table('platform_audit_events')->where('action', 'billing.plan_changed')->first();
    expect(json_decode((string) $audit->data, true)['after']['prices'])->toEqual(['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50], 'USD' => ['monthly_price' => 3_500, 'overage_price' => 15]])
        ->and(json_decode((string) $audit->data, true)['before']['prices'])->toEqual(['SAR' => null, 'USD' => null]);

    // prices.EGP is the plan row's price (what the previous release reads); it can't go, nor disagree with monthly_price
    curPrices($this->owner, 'starter', ['EGP' => ['monthly_price' => 54_900, 'overage_price' => 150]])->assertOk()->assertJsonPath('data.monthly_price', 54_900);
    expect(Catalog::table('billing_plans')->where('key', 'starter')->value('monthly_price'))->toBe(54_900)
        ->and(Catalog::table('billing_plan_prices')->where('currency', 'EGP')->count())->toBe(0);
    curPrices($this->owner, 'starter', ['EGP' => null])->assertUnprocessable();
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/starter', ['monthly_price' => 1, 'prices' => ['EGP' => ['monthly_price' => 2, 'overage_price' => 150]], 'reason' => 'x y z'])->assertUnprocessable();

    // strict: unknown currencies, extra fields, strings and out-of-range amounts are refused; nothing changes
    curPrices($this->owner, 'starter', ['KWD' => ['monthly_price' => 1_000, 'overage_price' => 5]])->assertUnprocessable();
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 1_000, 'overage_price' => 5, 'seats' => 3]])->assertUnprocessable();
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => '1000', 'overage_price' => 5]])->assertUnprocessable();
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => -1, 'overage_price' => 5]])->assertUnprocessable();
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 1_000]])->assertUnprocessable();
    expect(Catalog::table('billing_plan_prices')->where('plan_key', 'starter')->where('currency', 'SAR')->value('monthly_price'))->toBe(12_900);

    // only owner staff
    $finance = paSignIn(paUser(PlatformRole::Finance));
    curPrices($finance, 'starter', ['SAR' => ['monthly_price' => 1, 'overage_price' => 1]])->assertForbidden();

    // null stops selling in a currency
    curPrices($this->owner, 'starter', ['USD' => null])->assertOk();
    expect(Catalog::table('billing_plan_prices')->where('plan_key', 'starter')->pluck('currency')->all())->toBe(['SAR']);
});

it('serves the public catalogue per currency: only the plans sold in it, priced in it', function (): void {
    curPrices($this->owner, 'growth', ['SAR' => ['monthly_price' => 39_900, 'overage_price' => 40]])->assertOk();
    app('auth')->forgetGuards();
    $sar = test()->flushHeaders()->getJson('/v1/billing/plans?currency=SAR')->assertOk();
    expect(array_column($sar->json('data'), 'key'))->toBe(['growth'])
        ->and($sar->json('data.0'))->toMatchArray(['currency' => 'SAR', 'monthly_price' => 39_900, 'overage_price' => 40, 'annual_price' => intdiv(39_900 * 12 * 85, 100)])
        ->and($sar->json('meta.currency'))->toBe('SAR');
    // EGP stays the default, unchanged
    expect(array_column(test()->getJson('/v1/billing/plans')->assertOk()->json('data'), 'currency'))->toBe(['EGP', 'EGP', 'EGP']);
    expect(test()->getJson('/v1/billing/plans?currency=AED')->assertOk()->json('data'))->toBe([]);
    test()->getJson('/v1/billing/plans?currency=KWD')->assertUnprocessable();
});

it('bills a Saudi workspace in SAR: the offer, the invoice, the subscription and the renewal', function (): void {
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]])->assertOk();
    curCountry($this->ws, 'SA');

    $offer = inboxAs($this->h)->getJson('/v1/billing/offer')->assertOk();
    expect(array_column($offer->json('data'), 'key'))->toBe(['starter'])->and($offer->json('meta.currency'))->toBe('SAR');
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.currency'))->toBe('SAR');

    // a plan not sold in SAR is refused like an unknown one
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth', 'start_now' => true])->assertUnprocessable();

    $r = curActive($this->h, 'starter');
    expect($r['invoice'])->toMatchArray(['currency' => 'SAR', 'total' => 12_900]);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub)->toMatchArray(['currency' => 'SAR', 'status' => 'active'])->and($sub['plan'])->toMatchArray(['currency' => 'SAR', 'monthly_price' => 12_900, 'overage_price' => 50]);

    // orders past the bundle and the renewal: in SAR, at the SAR overage price
    setPlan('starter', ['included_orders' => 1]); // the running term keeps its copy (300): the renewal takes the new bundle
    $this->travel(31)->days();
    billCycle($this->ws);
    $invoice = inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0');
    expect($invoice)->toMatchArray(['kind' => 'subscription', 'currency' => 'SAR', 'total' => 12_900]);
});

it('bills a workspace in a country whose currency plans are not priced in (Kuwait) in USD', function (): void {
    curPrices($this->owner, 'pro', ['USD' => ['monthly_price' => 9_900, 'overage_price' => 5]])->assertOk();
    curCountry($this->ws, 'KW');
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('USD');
    $offer = inboxAs($this->h)->getJson('/v1/billing/offer')->assertOk();
    expect(array_column($offer->json('data'), 'key'))->toBe(['pro'])->and($offer->json('meta.currency'))->toBe('USD');
    expect(curActive($this->h, 'pro')['invoice'])->toMatchArray(['currency' => 'USD', 'total' => 9_900]);
});

it('keeps a running term in its currency when HQ changes the billing currency, and bills the month that ended in it', function (): void {
    curPrices($this->owner, 'starter', ['AED' => ['monthly_price' => 13_000, 'overage_price' => 60]])->assertOk();
    curActive($this->h, 'starter'); // EGP
    curOverride($this->owner, $this->ws, 'AED')->assertOk();
    setPlan('starter', ['included_orders' => 0]);

    // during the term: still EGP (an upgrade is priced in EGP, the offer too)
    expect(inboxAs($this->h)->getJson('/v1/billing/offer')->json('meta.currency'))->toBe('EGP');
    $this->travel(2)->days();
    billOrder($this->ws, 'X1');
    billOrder($this->ws, 'X2');

    // the renewal moves to AED; the month that ended (2 orders at the EGP overage price, 300 included: none over) …
    $this->travel(30)->days();
    billCycle($this->ws);
    $invoices = inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data');
    expect($invoices[0])->toMatchArray(['kind' => 'subscription', 'currency' => 'AED', 'total' => 13_000])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.currency'))->toBe('AED');

    // … and the next month's orders past the new bundle (0) are billed on the AED terms
    billOrder($this->ws, 'X3');
    $this->travel(31)->days();
    billCycle($this->ws);
    $latest = inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0');
    expect($latest['currency'])->toBe('AED')->and(collect($latest['lines'])->firstWhere('type', 'overage'))->toMatchArray(['quantity' => 1, 'unit_amount' => 60]);
});

it('puts the old currency\'s overage on its own invoice when a renewal changes the currency', function (): void {
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]])->assertOk();
    curActive($this->h, 'starter');
    // the running term's copy: bundle of 1
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    billOrder($this->ws, 'Y1');
    billOrder($this->ws, 'Y2');
    billOrder($this->ws, 'Y3');
    // a paid workspace's currency moves only by Trik HQ (#147): its country no longer does
    curOverride($this->owner, $this->ws, 'SAR')->assertOk();
    $this->travel(31)->days();
    billCycle($this->ws);

    $byKind = collect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data'))->groupBy('kind');
    expect($byKind['overage'][0])->toMatchArray(['currency' => 'EGP', 'total' => 2 * 150])
        ->and($byKind['subscription'][0])->toMatchArray(['currency' => 'SAR', 'total' => 12_900])
        ->and(array_column($byKind['subscription'][0]['lines'], 'type'))->toBe(['plan']);
});

it('spends credit only on invoices in its currency', function (): void {
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]])->assertOk();
    curCountry($this->ws, 'SA');
    inWs($this->ws, fn () => app(Credits::class)->grant(100_000, 'EGP', 'old EGP credit', null));

    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    expect($r['invoice'])->toMatchArray(['currency' => 'SAR', 'credit_applied' => 0, 'amount_due' => 12_900]);

    // HQ grants SAR credit (the subscription's currency by default): it pays the SAR invoice
    $finance = paSignIn(paUser(PlatformRole::Finance));
    $show = paAs($finance)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 20_000, 'reason' => 'Gulf launch'])->assertOk()->json('data');
    expect($show['credit'])->toMatchArray(['currency' => 'SAR', 'balance' => 20_000 - 12_900])->and($show['credit']['balances'])->toEqual(['EGP' => 100_000, 'SAR' => 7_100])
        ->and($show['invoices'][0])->toMatchArray(['status' => 'paid', 'credit_applied' => 12_900]);
    paAs($finance)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 1, 'currency' => 'KWD', 'reason' => 'nope'])->assertUnprocessable();
});

it('takes a fixed code only in its currency; a percent code works in any', function (): void {
    curPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]])->assertOk();
    curCountry($this->ws, 'SA');
    $finance = paSignIn(paUser(PlatformRole::Finance));
    $make = fn (array $body) => paAs($finance)->postJson('/v1/admin/billing/coupons', ['reason' => 'partner deal', 'duration' => 'once', ...$body]);
    $make(['code' => 'EGP100', 'kind' => 'fixed', 'value' => 10_000])->assertCreated()->assertJsonPath('data.currency', 'EGP');
    $make(['code' => 'SAR20', 'kind' => 'fixed', 'value' => 2_000, 'currency' => 'SAR'])->assertCreated()->assertJsonPath('data.currency', 'SAR');
    $make(['code' => 'HALF', 'kind' => 'percent', 'value' => 50])->assertCreated()->assertJsonPath('data.currency', null);
    $make(['code' => 'BAD1', 'kind' => 'percent', 'value' => 50, 'currency' => 'SAR'])->assertUnprocessable();
    $make(['code' => 'BAD2', 'kind' => 'fixed', 'value' => 50, 'currency' => 'KWD'])->assertUnprocessable();

    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'EGP100', 'start_now' => true])
        ->assertUnprocessable()->assertJsonPath('code', 'coupon-invalid')->assertJsonPath('reason', 'wrong_currency');
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'SAR20', 'start_now' => true])->assertOk()->json('data');
    expect($r['invoice'])->toMatchArray(['currency' => 'SAR', 'discount' => 2_000, 'total' => 10_900])
        ->and($r['subscription']['coupon'])->toBeNull(); // once: used up on this invoice

    $other = ownerWithWorkspace('Cairo Store');
    $p = billPost($other['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'coupon' => 'HALF', 'start_now' => true])->assertOk()->json('data.invoice');
    expect($p)->toMatchArray(['currency' => 'EGP', 'discount' => 24_950]);
});

it('caps or blocks orders past the bundle: billing and new confirmations', function (): void {
    $cw = confirmationWorkspace('Cap Store');
    $h = $cw['owner']['headers'];
    $ws = $cw['ws'];
    curActive($h, 'starter');
    // a bundle of 2: the running term's copy, and the plan for the renewal
    inWs($ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '2')")]));
    setPlan('starter', ['included_orders' => 2]);
    $order = fn (string $id) => inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder($id, '0101234'.str_pad((string) (crc32($id) % 10000), 4, '0')))->id);

    // only owners change it; the setting is validated
    $admin = teammate($ws, WorkspaceRole::Admin)['headers'];
    inboxAs($admin)->putJson('/v1/billing/overage', ['mode' => 'block'])->assertForbidden();
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'cap'])->assertUnprocessable();
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => -1])->assertUnprocessable();
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'stop'])->assertUnprocessable();
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 1])->assertOk()->assertJsonPath('data.overage', ['mode' => 'cap', 'cap' => 1]);

    // the bundle (2) and one extra order (the cap) are confirmed; the next one waits for a person
    foreach (['C1', 'C2', 'C3'] as $id) {
        $order($id);
    }
    $stopped = $order('C4');
    expect(inWs($ws, fn () => ConfirmationRun::query()->count()))->toBe(3)
        ->and(inWs($ws, fn () => DB::table('orders_events')->where('order_id', $stopped)->where('type', 'confirmation_skipped')->value('data')))->toContain('plan_limit')
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 4, 'overage_orders' => 1, 'overage_amount' => 150])
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data.overage'))->toMatchArray(['mode' => 'cap', 'cap' => 1, 'confirmations_stopped' => true]);

    // the month's invoice bills one extra order, not two
    $this->travel(31)->days();
    billCycle($ws);
    $overage = collect(inboxAs($h)->getJson('/v1/billing/invoices')->json('data.0.lines'))->firstWhere('type', 'overage');
    expect($overage)->toMatchArray(['quantity' => 1, 'amount' => 150]);

    // block: nothing past the bundle; allow (the default) again: every order goes out
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'block'])->assertOk()->assertJsonPath('data.overage', ['mode' => 'block', 'cap' => null]);
    $order('B1');
    $order('B2');
    $blocked = $order('B3');
    expect(inWs($ws, fn () => DB::table('orders_events')->where('order_id', $blocked)->where('type', 'confirmation_skipped')->exists()))->toBeTrue();
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    $runs = inWs($ws, fn () => ConfirmationRun::query()->count());
    $order('A1');
    expect(inWs($ws, fn () => ConfirmationRun::query()->count()))->toBe($runs + 1);
    expect(inWs($ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $ws)->where('action', 'billing.overage_changed')->count()))->toBe(3);
});

it('never stops confirmations during the trial, where billing is off, or in another workspace', function (): void {
    $cw = confirmationWorkspace('Trial Store');
    $ws = $cw['ws'];
    inboxAs($cw['owner']['headers'])->putJson('/v1/billing/overage', ['mode' => 'block'])->assertOk();
    inWs($ws, fn () => DB::table('billing_subscriptions')->update(['trial_included_orders' => 0]));
    $id = inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder('T1'))->id);
    expect(app(BillingGate::class)->confirmationBlocked($ws, $id))->toBeFalse()
        ->and(inWs($ws, fn () => ConfirmationRun::query()->count()))->toBe(1);

    // the setting is the workspace's own: another workspace's owner can't read or change it (its own subscription answers)
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    expect(inWs($ws, fn () => DB::table('billing_subscriptions')->value('overage_mode')))->toBe('block');
    inboxAs([...$this->h, 'X-Workspace-Id' => $ws])->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertForbidden();
    expect(inWs($ws, fn () => DB::table('billing_subscriptions')->value('overage_mode')))->toBe('block');

    config(['trik.features.billing' => 'none']);
    expect(app(BillingGate::class)->confirmationBlocked($ws, $id))->toBeFalse();
    inboxAs($cw['owner']['headers'])->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertNotFound();
});

it('keeps extra orders already let through when the setting is lowered, and never bills held-back ones when it is raised', function (): void {
    $cw = confirmationWorkspace('Switch Store');
    $h = $cw['owner']['headers'];
    $ws = $cw['ws'];
    curActive($h, 'starter');
    inWs($ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '2')")]));
    setPlan('starter', ['included_orders' => 2]);
    $order = fn (string $id) => inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder($id, '0101234'.str_pad((string) (crc32($id) % 10000), 4, '0')))->id);
    $runs = fn (): int => inWs($ws, fn () => ConfirmationRun::query()->count());

    // allow: the bundle (2) and two extra orders go out; then the owner blocks before the month closes
    foreach (['S1', 'S2', 'S3', 'S4'] as $id) {
        $order($id);
    }
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'block'])->assertOk();
    $order('S5');
    expect($runs())->toBe(4)
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 5, 'overage_orders' => 2, 'overage_amount' => 300])
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data.overage.confirmations_stopped'))->toBeTrue();
    $this->travel(31)->days();
    billCycle($ws);
    // the two extra orders that were confirmed are billed; the held-back one is not
    expect(collect(inboxAs($h)->getJson('/v1/billing/invoices')->json('data.0.lines'))->firstWhere('type', 'overage'))->toMatchArray(['quantity' => 2, 'amount' => 300]);

    // a new month under block: the bundle, then one held back; allow again: only the orders after it are billed
    foreach (['T1', 'T2', 'T3'] as $id) {
        $order($id);
    }
    expect($runs())->toBe(6);
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    $order('T4');
    expect($runs())->toBe(7)
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 4, 'overage_orders' => 1]);

    // cap at 2 after one extra order: one more goes out, then confirmations stop
    inboxAs($h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 2])->assertOk();
    $order('T5');
    $order('T6');
    expect($runs())->toBe(8)
        ->and(inboxAs($h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 6, 'overage_orders' => 2]);
    $this->travel(31)->days();
    billCycle($ws);
    expect(collect(inboxAs($h)->getJson('/v1/billing/invoices')->json('data.0.lines'))->firstWhere('type', 'overage'))->toMatchArray(['quantity' => 2, 'amount' => 300]);
});

it('never adds open invoices in two currencies together on the organization page', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    inWs($this->ws, function (): void {
        $sub = Subscription::query()->sole();
        $sub->forceFill(['currency' => 'SAR'])->save();
        $line = fn (int $amount): array => ['type' => 'overage', 'description' => 'x', 'quantity' => 1, 'unit_amount' => $amount, 'amount' => $amount];
        app(Invoices::class)->issue($sub, 'starter', Interval::Month, InvoiceKind::Overage, [$line(300)], now()->toImmutable()->subMonth(), now()->toImmutable(), 'k-egp', 'EGP');
        app(Invoices::class)->issue($sub, 'starter', Interval::Month, InvoiceKind::Overage, [$line(5_000)], now()->toImmutable()->subMonth(), now()->toImmutable(), 'k-sar');
    });
    $org = (string) Catalog::table('workspaces')->where('id', $this->ws)->value('organization_id');
    $row = collect(app(OrganizationBilling::class)->summary($org))->firstWhere('workspace.id', $this->ws);

    expect($row)->toMatchArray(['currency' => 'SAR', 'amount_due' => 5_000])
        ->and((array) $row['amounts_due'])->toEqual(['EGP' => 300, 'SAR' => 5_000]);
});
