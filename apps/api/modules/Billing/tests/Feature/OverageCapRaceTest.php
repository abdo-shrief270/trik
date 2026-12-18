<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/../BillingHelpers.php';

/*
 * The overage cap is race-safe (#590 follow-up): the decision locks the subscription row and counts the order on the
 * meter before counting the others, so two orders arriving together (their meter rows not written yet: the listener
 * runs after each order's commit) can't both take the last extra order the cap lets through.
 */
beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false]);
    $this->seller = ownerWithWorkspace('Race Store');
    $this->ws = $this->seller['workspace'];
    $r = billPost($this->seller['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($this->seller['headers'], "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
    // a bundle of 1 and a cap of 1 extra order: two orders go out this period, no more
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    inboxAs($this->seller['headers'])->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 1])->assertOk();
});

/** Orders whose meter rows the listener hasn't written yet (they arrived together). */
function raceOrders(string $ws, array $ids): array
{
    $orders = array_map(fn (string $id): string => billOrder($ws, $id), $ids);
    inWs($ws, fn () => DB::table('billing_usage')->whereIn('order_id', $orders)->delete());

    return $orders;
}

it('lets exactly the bundle and the cap through when orders arrive together', function (): void {
    [$a, $b, $c] = raceOrders($this->ws, ['R1', 'R2', 'R3']);
    $gate = app(BillingGate::class);

    // before: each decision counted only the meter rows already written, so all three went out (bundle 1 + cap 1 = 2)
    expect($gate->confirmationBlocked($this->ws, $a))->toBeFalse()
        ->and($gate->confirmationBlocked($this->ws, $b))->toBeFalse()
        ->and($gate->confirmationBlocked($this->ws, $c))->toBeTrue();
    // each decided order is on the meter (counted once), so the cycle bills what the decisions saw
    expect(inWs($this->ws, fn () => DB::table('billing_usage')->count()))->toBe(3);
});

it('decides under the subscription row lock, on the row (not the cached state)', function (): void {
    [$a] = raceOrders($this->ws, ['L1']);
    $db = shardOf($this->ws); // the workspace's shard (the default connection on one database)
    $db->enableQueryLog();
    app(BillingGate::class)->confirmationBlocked($this->ws, $a);
    $sql = collect($db->getQueryLog())->pluck('query')->implode("\n");
    $db->disableQueryLog();
    expect($sql)->toMatch('/from "billing_subscriptions".*for update/s');

    // the cached state says cap; the row says allow (changed by another worker this instant): the row wins
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['overage_mode' => 'allow', 'overage_cap' => null]));
    [$x, $y] = raceOrders($this->ws, ['L2', 'L3']);
    expect(app(BillingGate::class)->confirmationBlocked($this->ws, $x))->toBeFalse()
        ->and(app(BillingGate::class)->confirmationBlocked($this->ws, $y))->toBeFalse();
});

it('takes no lock when the setting lets every order through', function (): void {
    inboxAs($this->seller['headers'])->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    [$a] = raceOrders($this->ws, ['N1']);
    $db = shardOf($this->ws);
    $db->enableQueryLog();
    expect(app(BillingGate::class)->confirmationBlocked($this->ws, $a))->toBeFalse();
    $sql = collect($db->getQueryLog())->pluck('query')->implode("\n");
    $db->disableQueryLog();
    expect($sql)->not->toContain('for update');
});
