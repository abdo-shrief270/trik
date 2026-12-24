<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use App\Support\Mail\TrikMail;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Application\Subscriptions;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../BillingHelpers.php';

/* Plans, the trial, self-service changes, renewals and dunning (#147, #148, #150, #151, #149). */

/** The email's English text, from the data the billing code really hands over. */
function bnText(BillingNotice $n): string
{
    app()->setLocale('en');
    $mail = $n->toMail(new AnonymousNotifiable);

    return $mail instanceof TrikMail ? $mail->plainText() : '';
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false]);
    $this->seller = ownerWithWorkspace('Nour Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    config(['sanctum.expiration' => null]);
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk(); // billing starts at sign-up (the cycle's next run)
});

function billInvoices(array $h): array
{
    return inboxAs($h)->getJson('/v1/billing/invoices')->assertOk()->json('data');
}

it('serves the plan catalogue to anyone, in piastres, with the annual price and the trial', function (): void {
    app('auth')->forgetGuards();
    $plans = test()->flushHeaders()->getJson('/v1/billing/plans')->assertOk();
    expect(array_column($plans->json('data'), 'key'))->toBe(['starter', 'growth', 'pro'])
        ->and($plans->json('data.1'))->toMatchArray(['monthly_price' => 149_900, 'annual_price' => intdiv(149_900 * 12 * 85, 100), 'included_orders' => 1_500, 'overage_price' => 100, 'seats' => 5])
        ->and($plans->json('meta.trial'))->toBe(['days' => 14, 'plan' => 'growth', 'included_orders' => 100])
        ->and($plans->json('meta.vat.enabled'))->toBeFalse();
});

it('starts a 14-day trial on sign-up, with full access', function (): void {
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk()->json('data');
    expect($sub['status'])->toBe('trialing')->and($sub['plan']['key'])->toBe('growth')->and($sub['trial']['days_left'])->toBe(14)
        ->and($sub['trial']['included_orders'])->toBe(100)->and($sub['access'])->toBe(['state' => 'full', 'reason' => null, 'grace_ends_at' => null])
        ->and($sub['open_invoice'])->toBeNull()->and($sub['payment_method'])->toBeNull();
    expect(app(BillingGate::class)->restriction($this->ws))->toBeNull();
});

it('is behind the billing feature, and owner-only for changes', function (): void {
    config(['trik.features.billing' => 'none']);
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertNotFound();
    config(['trik.features.billing' => 'all']);

    $admin = teammate($this->ws, WorkspaceRole::Admin);
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($admin['headers'])->getJson('/v1/billing/subscription')->assertOk();
    inboxAs($admin['headers'])->getJson('/v1/billing/usage')->assertOk();
    billPost($admin['headers'], '/v1/billing/subscription', ['plan' => 'pro'])->assertForbidden();
    billPost($admin['headers'], '/v1/billing/subscription/cancel')->assertForbidden();
    billPost($admin['headers'], '/v1/billing/exports')->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/billing/subscription')->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/billing/invoices')->assertForbidden();

    // owners keep billing: a custom role can't carry it
    inboxAs($this->h)->postJson('/v1/workspace/roles', ['name' => 'Accounts', 'permissions' => ['billing.subscription.view', 'billing.subscription.manage', 'billing.exports.create']])
        ->assertUnprocessable()->assertJsonValidationErrors(['permissions.1', 'permissions.2'])->assertJsonMissingValidationErrors(['permissions.0']);

    // another workspace's owner: not a member here
    $other = ownerWithWorkspace('Other');
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/billing/subscription')->assertForbidden();
});

it('records a plan chosen during the trial and starts it when the trial ends: unpaid, it is past due until paid', function (): void {
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk()
        ->assertJsonPath('data.subscription.status', 'trialing')->assertJsonPath('data.subscription.plan.key', 'starter')
        ->assertJsonPath('data.subscription.plan_chosen', true)->assertJsonPath('data.invoice', null)->assertJsonPath('data.checkout', null);
    expect(billInvoices($this->h))->toBe([]);

    $this->travel(14)->days();
    $this->travel(1)->minutes();
    expect(billCycle($this->ws))->toMatchArray(['invoices' => 1, 'charges' => 0]);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('past_due')->and($sub['access']['state'])->toBe('full')->and($sub['open_invoice']['amount_due'])->toBe(49_900);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'invoice_due');

    [$invoice] = billInvoices($this->h);
    expect($invoice)->toMatchArray(['kind' => 'subscription', 'status' => 'open', 'total' => 49_900, 'amount_due' => 49_900, 'plan' => 'starter'])
        ->and($invoice['number'])->toMatch('/^TRK-\d{4}-\d{6}$/')->and($invoice['lines'][0]['type'])->toBe('plan');

    billPay($this->h, $invoice['id'])->assertOk()->assertJsonPath('data.status', 'paid');
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('active')->and($sub['payment_method']['last4'])->toBe('4242')->and($sub['open_invoice'])->toBeNull();
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'payment_received'
        && str_contains(bnText($n), 'We received EGP ') && str_contains(bnText($n), 'Next payment: ')
        && $n->data['amount'] === '499.00 EGP'); // what v1.7.0 reads, if a rollback finds this email in the queue

    // a month on: the renewal is charged to the saved method
    $this->travel(1)->months();
    billCycle($this->ws);
    $invoices = billInvoices($this->h);
    expect($invoices)->toHaveCount(2)->and($invoices[0]['status'])->toBe('paid')->and($invoices[0]['kind'])->toBe('subscription');
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('active');
});

it('expires a trial nobody chose a plan for: a banner and no new campaigns, then a plan starts again once paid', function (): void {
    $this->travel(11)->days();
    billCycle($this->ws);
    Notification::assertSentOnDemandTimes(BillingNotice::class, 1);
    billCycle($this->ws); // the same reminder isn't sent twice
    Notification::assertSentOnDemandTimes(BillingNotice::class, 1);
    $this->travel(2)->days();
    billCycle($this->ws);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'trial_ending' && $n->data['days'] === 1
        && $n->data['confirmed'] === 0 && str_contains(bnText($n), 'ends in 1 day, on '));

    $this->travel(2)->days();
    expect(app(BillingGate::class)->restriction($this->ws))->toBe('trial_ended'); // before the cycle runs, too
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('expired')->and($sub['access'])->toMatchArray(['state' => 'limited', 'reason' => 'trial_ended']);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'trial_ended');

    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth', 'interval' => 'year'])->assertOk();
    expect($r->json('data.invoice'))->toMatchArray(['kind' => 'start', 'total' => intdiv(149_900 * 12 * 85, 100)])
        ->and($r->json('data.checkout.gateway'))->toBe('fake')->and($r->json('data.checkout.url'))->toContain('/settings/billing/fake-checkout?payment=');
    // choosing again replaces the unpaid start invoice
    $again = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth', 'interval' => 'year'])->assertOk()->json('data');
    expect(collect(billInvoices($this->h))->pluck('status')->sort()->values()->all())->toBe(['open', 'void']);

    billPost($this->h, "/v1/billing/payments/{$again['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid'])->assertOk();
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('active')->and($sub['interval'])->toBe('year')->and($sub['access']['state'])->toBe('full')
        ->and(substr($sub['term_ends_at'], 0, 10))->toBe(now()->addYear()->toDateString());
    expect(app(BillingGate::class)->restriction($this->ws))->toBeNull();
});

it('ends the trial early when the seller pays now', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro', 'start_now' => true])->assertOk()->json('data');
    expect($r['invoice']['kind'])->toBe('start')->and($r['subscription']['status'])->toBe('trialing');
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'failed'])->assertOk()->assertJsonPath('data.status', 'failed');
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('trialing'); // a declined checkout changes nothing
    Notification::assertNothingSent();

    billPay($this->h, $r['invoice']['id']);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('active')->and($sub['plan']['key'])->toBe('pro')->and($sub['trial'])->toBeNull();
});

it('bills the plan that was chosen when the seller leaves the checkout, not the trial\'s own plan', function (): void {
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'interval' => 'year', 'start_now' => true])->assertOk()
        ->assertJsonPath('data.subscription.status', 'trialing')
        ->assertJsonPath('data.subscription.plan.key', 'starter')->assertJsonPath('data.subscription.interval', 'year'); // the page says which plan starts

    $this->travel(14)->days();
    $this->travel(1)->minutes();
    billCycle($this->ws);
    [$invoice] = array_values(array_filter(billInvoices($this->h), fn (array $i): bool => $i['status'] === 'open'));
    expect($invoice)->toMatchArray(['kind' => 'subscription', 'plan' => 'starter', 'total' => intdiv(49_900 * 12 * 85, 100)]);
});

it('bills the last plan chosen once, however late an earlier checkout is paid', function (bool $afterTheTrial): void {
    $left = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->assertJsonPath('data.subscription.open_invoice', null); // the choice that counts
    $pay = fn () => billPost($this->h, "/v1/billing/payments/{$left['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid'])->assertOk();
    $trialEnds = function (): void {
        $this->travel(14)->days();
        $this->travel(1)->minutes();
        billCycle($this->ws);
        billCycle($this->ws);
    };
    if ($afterTheTrial) {
        $trialEnds();
        $pay();
    } else {
        $pay();
        expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['status' => 'trialing', 'credit_balance' => 49_900]);
        $trialEnds();
    }
    $live = array_values(array_filter(billInvoices($this->h), fn (array $i): bool => $i['status'] !== 'void'));
    expect($live)->toHaveCount(1)->and($live[0])->toMatchArray(['kind' => 'subscription', 'plan' => 'growth', 'total' => 149_900, 'credit_applied' => 49_900, 'amount_due' => 100_000]);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.plan.key'))->toBe('growth');
})->with(['paid during the trial' => [false], 'paid after it ended' => [true]]);

it('starts the chosen plan once when its own checkout is paid after the trial ended', function (): void {
    $left = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $this->travel(14)->days();
    $this->travel(1)->minutes();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('past_due');
    billPost($this->h, "/v1/billing/payments/{$left['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid'])->assertOk();
    billCycle($this->ws);
    $live = array_values(array_filter(billInvoices($this->h), fn (array $i): bool => $i['status'] !== 'void'));
    expect($live)->toHaveCount(1)->and($live[0])->toMatchArray(['status' => 'paid', 'plan' => 'starter', 'total' => 49_900]);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['status' => 'active', 'credit_balance' => 0]);
});

/** An active monthly subscription on $plan, paid, with a saved method; returns nothing. */
function billActive(array $h, string $plan, string $interval = 'month'): void
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'interval' => $interval, 'start_now' => true])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
}

it('upgrades at once with a prorated charge, and downgrades at the end of the term', function (): void {
    billActive($this->h, 'starter');
    $this->travel(10)->days();
    $sub = inWs($this->ws, fn () => DB::table('billing_subscriptions')->first());
    $termStart = CarbonImmutable::parse((string) $sub->anchor_at);
    $termEnd = CarbonImmutable::parse((string) $sub->term_ends_at);
    $expected = intdiv((149_900 - 49_900) * (int) now()->diffInSeconds($termEnd, true), (int) $termStart->diffInSeconds($termEnd, true));

    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->json('data');
    expect($r['subscription']['plan']['key'])->toBe('growth')->and($r['charging'])->toBeTrue()
        ->and($r['invoice']['kind'])->toBe('proration')->and($r['invoice']['total'])->toBe($expected);
    expect(billInvoices($this->h)[0]['status'])->toBe('paid'); // charged to the saved card (sync queue)

    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk()
        ->assertJsonPath('data.subscription.plan.key', 'growth')->assertJsonPath('data.subscription.pending_change.plan', 'starter')
        ->assertJsonPath('data.invoice', null);
    // choosing the current plan drops the pending change
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->assertJsonPath('data.subscription.pending_change', null);
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk();

    $this->travel(21)->days();
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['plan']['key'])->toBe('starter')->and($sub['pending_change'])->toBeNull();
    expect(billInvoices($this->h)[0])->toMatchArray(['kind' => 'subscription', 'plan' => 'starter', 'total' => 49_900, 'status' => 'paid']);
});

it('prorates an upgrade over the term\'s real length on a 31st anchor (follow-up 2026-12-22)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00:00', 'UTC'));
    billActive($this->h, 'starter');
    $sub = inWs($this->ws, fn () => DB::table('billing_subscriptions')->first());
    expect(CarbonImmutable::parse((string) $sub->term_ends_at)->toDateString())->toBe('2027-02-28');

    $this->travelTo(CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC'));
    // 14 of the term's 28 days are left: half the difference (the old rule took 28 Jan as the start: 14 of 31 days)
    $termEnd = CarbonImmutable::parse('2027-02-28 10:00:00', 'UTC');
    $expected = intdiv((149_900 - 49_900) * (int) now()->diffInSeconds($termEnd, true), (int) CarbonImmutable::parse('2027-01-31 10:00:00', 'UTC')->diffInSeconds($termEnd, true));
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->json('data');
    expect($r['invoice']['kind'])->toBe('proration')->and($r['invoice']['total'])->toBe($expected)->and($expected)->toBe(50_000);
});

it('finds the term\'s start from the anchor, monthly and yearly', function (): void {
    $sub = fn (string $anchor, string $ends, string $interval): Subscription => (new Subscription)
        ->forceFill(['anchor_at' => CarbonImmutable::parse($anchor), 'term_ends_at' => CarbonImmutable::parse($ends), 'interval' => $interval]);
    $start = fn ($s): string => Subscriptions::termStart($s)->toDateString();

    expect($start($sub('2027-01-31', '2027-02-28', 'month')))->toBe('2027-01-31')
        ->and($start($sub('2027-01-31', '2027-04-30', 'month')))->toBe('2027-03-31') // the third term
        ->and($start($sub('2027-01-30', '2027-03-30', 'month')))->toBe('2027-02-28')
        ->and($start($sub('2028-02-29', '2029-02-28', 'year')))->toBe('2028-02-29')
        ->and($start($sub('2027-01-31', '2028-02-29', 'year')))->toBe('2027-02-28') // a yearly term from the 2nd cycle of a 31st anchor
        ->and($start($sub('2027-05-15', '2027-06-15', 'month')))->toBe('2027-05-15');
});

it('bills orders past the bundle at the end of the month', function (): void {
    setPlan('starter', ['included_orders' => 2]);
    billActive($this->h, 'starter');
    foreach (['A', 'B', 'C', 'D', 'E'] as $id) {
        billOrder($this->ws, $id);
    }
    $usage = inboxAs($this->h)->getJson('/v1/billing/usage')->assertOk()->json('data');
    expect($usage)->toMatchArray(['used' => 5, 'included' => 2, 'remaining' => 0, 'overage_orders' => 3, 'overage_amount' => 450, 'trial' => false]);

    $this->travel(1)->months();
    billCycle($this->ws);
    $invoice = billInvoices($this->h)[0];
    expect(array_column($invoice['lines'], 'type'))->toBe(['plan', 'overage'])
        ->and($invoice['lines'][1])->toMatchArray(['quantity' => 3, 'unit_amount' => 150, 'amount' => 450])->and($invoice['total'])->toBe(49_900 + 450);
    billCycle($this->ws); // safe to run again
    expect(billInvoices($this->h))->toHaveCount(2);
});

it('bills an annual plan once a year and its overage every month', function (): void {
    setPlan('growth', ['included_orders' => 1]);
    billActive($this->h, 'growth', 'year');
    billOrder($this->ws, 'A');
    billOrder($this->ws, 'B');
    $this->travel(1)->months();
    billCycle($this->ws);
    $invoices = billInvoices($this->h);
    expect($invoices[0])->toMatchArray(['kind' => 'overage', 'total' => 100, 'status' => 'paid'])->and($invoices)->toHaveCount(2);
    $this->travel(1)->months();
    billCycle($this->ws);
    expect(billInvoices($this->h))->toHaveCount(2); // no orders, no invoice
    $this->travel(10)->months();
    billCycle($this->ws);
    expect(billInvoices($this->h)[0])->toMatchArray(['kind' => 'subscription', 'total' => intdiv(149_900 * 12 * 85, 100)]);
});

it('cancels at the end of the term, can be resumed before, and limits the workspace after', function (): void {
    billActive($this->h, 'starter');
    billPost($this->h, '/v1/billing/subscription/cancel')->assertOk()->assertJsonPath('data.cancel_at_period_end', true);
    billPost($this->h, '/v1/billing/subscription/cancel')->assertConflict()->assertJsonPath('code', 'subscription-not-running');
    billPost($this->h, '/v1/billing/subscription/resume')->assertOk()->assertJsonPath('data.cancel_at_period_end', false);
    billPost($this->h, '/v1/billing/subscription/resume')->assertConflict()->assertJsonPath('code', 'subscription-not-cancelling');
    billPost($this->h, '/v1/billing/subscription/cancel')->assertOk();

    $this->travel(1)->months();
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('cancelled')->and($sub['access']['reason'])->toBe('cancelled')->and(billInvoices($this->h))->toHaveCount(1);
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->whereIn('action', ['billing.cancelled', 'billing.resumed', 'billing.plan_chosen'])->count()))->toBe(4);
});

it('runs dunning on a declined card: retries, then limits after the grace period, then cancels', function (): void {
    billActive($this->h, 'starter');
    inWs($this->ws, fn () => DB::table('billing_payment_methods')->update(['token' => encrypt('fake_decline_1', false)]));
    $this->travel(1)->months();
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('past_due')->and($sub['access']['state'])->toBe('full')->and($sub['access']['grace_ends_at'])->not->toBeNull();
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'payment_failed'
        && str_contains(bnText($n), 'We try again on: ') && str_contains(bnText($n), 'If it is still unpaid on '));
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro'])->assertConflict()->assertJsonPath('code', 'billing-past-due');

    $failed = fn (): int => inWs($this->ws, fn () => DB::table('billing_payments')->where('status', 'failed')->count());
    expect($failed())->toBe(1);
    $this->travel(1)->days();
    billCycle($this->ws);
    expect($failed())->toBe(2);
    billCycle($this->ws); // not again before the next retry day
    expect($failed())->toBe(2);
    $this->travel(6)->days();
    billCycle($this->ws);
    expect($failed())->toBe(3)->and(app(BillingGate::class)->restriction($this->ws))->toBe('payment_overdue');
    // past the grace day the email no longer says that nothing has stopped, nor names a day gone by
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'payment_failed' && $n->data['grace_ends'] === ''
        && $n->data['amount'] !== '' && ! str_contains(bnText($n), 'Nothing has stopped yet') && ! str_contains(bnText($n), 'still unpaid on'));

    // paying the invoice at a checkout clears it
    $open = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.open_invoice.id');
    billPay($this->h, $open, save: false)->assertOk();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('active')
        ->and(app(BillingGate::class)->restriction($this->ws))->toBeNull();
});

it('cancels a subscription still unpaid 30 days after the first failure', function (): void {
    billActive($this->h, 'starter');
    inWs($this->ws, fn () => DB::table('billing_payment_methods')->delete());
    $this->travel(1)->months();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('past_due');
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['status' => 'cancelled'])
        ->and(app(BillingGate::class)->restriction($this->ws))->toBe('cancelled');
});

it('adds VAT when it is on, rounded half up to the piastre', function (): void {
    config(['billing.vat.enabled' => true]);
    setPlan('starter', ['monthly_price' => 49_999]);
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data.invoice');
    expect($r)->toMatchArray(['subtotal' => 49_999, 'tax_rate_basis_points' => 1400, 'tax' => 7000, 'total' => 56_999]);
});

it('keeps invoices to their workspace and prints them safely', function (): void {
    billActive($this->h, 'starter');
    $invoice = billInvoices($this->h)[0];
    Catalog::table('workspaces')->where('id', $this->ws)->update(['name' => '<script>alert(1)</script>']);
    $html = inboxAs($this->h)->get("/v1/billing/invoices/{$invoice['id']}/html")->assertOk();
    expect($html->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($html->getContent())->toContain($invoice['number'])->not->toContain('<script>');

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/billing/invoices/{$invoice['id']}")->assertNotFound();
    inboxAs($other['headers'])->get("/v1/billing/invoices/{$invoice['id']}/html")->assertNotFound();
    billPost($other['headers'], "/v1/billing/invoices/{$invoice['id']}/pay")->assertNotFound();
    $method = inboxAs($this->h)->getJson('/v1/billing/payment-methods')->json('data.0.id');
    inboxAs($other['headers'])->deleteJson("/v1/billing/payment-methods/{$method}")->assertNotFound();
    inboxAs($this->h)->deleteJson("/v1/billing/payment-methods/{$method}")->assertNoContent();
    billPost($this->h, "/v1/billing/invoices/{$invoice['id']}/pay")->assertConflict()->assertJsonPath('code', 'invoice-not-open');
});

it('settles payments from signed gateway webhooks only, once', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $payment = $r['checkout']['payment_id'];

    billWebhook(['payment_id' => $payment, 'status' => 'paid'], 'forged')->assertUnauthorized();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('trialing');
    billWebhook(['payment_id' => (string) Str::uuid(), 'status' => 'paid'])->assertOk(); // unknown: nothing to do

    billWebhook(['payment_id' => $payment, 'status' => 'paid', 'save_method' => true])->assertOk();
    billWebhook(['payment_id' => $payment, 'status' => 'failed'])->assertOk(); // a replay or a late failure changes nothing
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['status'])->toBe('active')->and($sub['payment_method']['brand'])->toBe('visa');
    expect(inWs($this->ws, fn () => DB::table('billing_payment_methods')->value('token')))->not->toContain('fake_ok'); // encrypted at rest
});

it('refuses the fake gateway in production', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    app()->detectEnvironment(fn (): string => 'production');
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid'])->assertNotFound();
    billWebhook(['payment_id' => $r['checkout']['payment_id'], 'status' => 'paid'])->assertUnauthorized();
    billPost($this->h, "/v1/billing/invoices/{$r['invoice']['id']}/pay")->assertStatus(503)->assertJsonPath('code', 'gateway-unavailable');
    app()->detectEnvironment(fn (): string => 'testing');
});

it('ignores forged fields when choosing a plan', function (): void {
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'enterprise'])->assertUnprocessable();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'status' => 'active', 'workspace_id' => (string) Str::uuid(), 'trial_ends_at' => '2099-01-01', 'monthly_price' => 1])
        ->assertOk()->assertJsonPath('data.subscription.status', 'trialing')->assertJsonPath('data.subscription.plan.monthly_price', 49_900);
    expect(inWs($this->ws, fn () => DB::table('billing_subscriptions')->value('workspace_id')))->toBe($this->ws);
});

it('says whether the checkout a payer comes back from was really paid', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $url = "/v1/billing/payments/{$r['checkout']['payment_id']}";
    $read = fn () => inboxAs($this->h)->getJson($url)->assertOk();
    expect($read()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.invoice_status', 'open')->assertJsonPath('data.completed_at', null)->getContent())
        ->not->toContain('fake-checkout'); // never the checkout's address

    billPost($this->h, "{$url}/fake-complete", ['outcome' => 'failed'])->assertOk();
    $read()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.invoice_status', 'open');
    billPost($this->h, "{$url}/fake-complete", ['outcome' => 'paid'])->assertOk();
    $read()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.invoice_status', 'paid')->assertJsonPath('data.invoice_id', $r['invoice']['id']);

    $other = ownerWithWorkspace('Not theirs');
    inboxAs($other['headers'])->getJson($url)->assertNotFound();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson($url)->assertForbidden();
    inboxAs($this->h)->getJson('/v1/billing/payments/'.Str::uuid())->assertNotFound();
});
