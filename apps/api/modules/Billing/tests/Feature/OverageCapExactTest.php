<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Application\AccessCache;
use Modules\Billing\Application\UsageMeter;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\RecordOrder;

require_once __DIR__.'/../BillingHelpers.php';

/*
 * The cap decision, polished (Part of #147, owner 2026-12-22):
 *  - two statements fewer: the order is counted on the meter and its own `counted_at` comes back inside the count (one
 *    statement), then the decision is written; same lock order (the subscription row, then the meter);
 *  - exact: an order not sent for confirmation (not COD, the engine off...) is marked `unsent` on the meter and counts
 *    against every later decision, also one for an order that entered before it, so no confirmation goes out past the
 *    bundle + the cap.
 */
beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false]);
    $this->cw = confirmationWorkspace('Exact Store');
    $this->ws = $this->cw['ws'];
    $this->h = $this->cw['owner']['headers'];
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
    // a bundle of 1 and a cap of 1: two orders use the period, no more
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 1])->assertOk();
});

function exOrder(string $ws, string $id, string $payment = 'cod'): string
{
    return inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder($id, '0101234'.str_pad((string) (crc32($id) % 10000), 4, '0'), payment: $payment))->id);
}

/** @return array<string, string|null> order id => gate */
function exGates(string $ws): array
{
    return inWs($ws, fn () => DB::table('billing_usage')->pluck('gate', 'order_id')->all());
}

it('marks an order not sent for confirmation on the meter, after the engine has looked at it', function (): void {
    $sent = exOrder($this->ws, 'M1');
    $prepaid = exOrder($this->ws, 'M2', 'prepaid'); // not COD: the engine doesn't send it
    expect(exGates($this->ws))->toEqual([$sent => 'allowed', $prepaid => 'unsent'])
        ->and(inWs($this->ws, fn () => ConfirmationRun::query()->count()))->toBe(1);

    // a decision is never overwritten by the mark
    app(AccessCache::class)->confirmationNotSent($this->ws, $sent);
    expect(exGates($this->ws)[$sent])->toBe('allowed');

    // the order not sent is billed like any counted order (it used the cap's room)
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 2, 'overage_orders' => 1]);
});

it('counts an order not sent for confirmation that entered between an order and its decision: never one confirmation more', function (): void {
    $first = exOrder($this->ws, 'I1'); // the bundle
    // an order whose confirmation hasn't started yet: it entered Trik, the engine hasn't looked at it
    $this->travel(2)->seconds();
    inWs($this->ws, fn () => ConfirmationSettings::query()->update(['enabled' => false]));
    $pending = exOrder($this->ws, 'I2');
    inWs($this->ws, function () use ($pending): void {
        DB::table('billing_usage')->where('order_id', $pending)->update(['gate' => null]);
        ConfirmationSettings::query()->update(['enabled' => true]);
    });
    // after it, an order the engine doesn't send (prepaid) takes the cap's room before the first one is decided
    $this->travel(2)->seconds();
    $prepaid = exOrder($this->ws, 'I3', 'prepaid');

    // before: only the orders that entered before it counted, so it went out (2 confirmations + 1 order = 3 used)
    expect(inWs($this->ws, fn () => app(ConfirmationEngine::class)->start($pending)))->toBeNull();
    expect(exGates($this->ws))->toEqual([$first => 'allowed', $pending => 'blocked', $prepaid => 'unsent'])
        ->and(inWs($this->ws, fn () => ConfirmationRun::query()->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $pending)->where('type', 'confirmation_skipped')->value('data')))->toContain('plan_limit')
        ->and(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 3, 'overage_orders' => 1])
        ->and(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data.overage'))->toMatchArray(['confirmations_stopped' => true, 'held_back' => 1]);

    // the period bills the bundle and the one extra order
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(collect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0.lines'))->firstWhere('type', 'overage'))->toMatchArray(['quantity' => 1, 'amount' => 150]);
});

it('still lets an earlier order through before a later undecided one, with orders not sent around them', function (): void {
    $prepaid = exOrder($this->ws, 'F0', 'prepaid'); // the bundle, used by an order not sent
    inWs($this->ws, fn () => ConfirmationSettings::query()->update(['enabled' => false]));
    $this->travel(2)->seconds();
    $early = exOrder($this->ws, 'F1');
    $this->travel(2)->seconds();
    $late = exOrder($this->ws, 'F2');
    inWs($this->ws, function () use ($early, $late): void {
        DB::table('billing_usage')->whereIn('order_id', [$early, $late])->update(['gate' => null]); // both in flight
        ConfirmationSettings::query()->update(['enabled' => true]);
    });
    $gate = app(BillingGate::class);

    // the later one is decided first: the earlier undecided one counts against it, not the other way round
    expect($gate->confirmationBlocked($this->ws, $late))->toBeTrue()
        ->and($gate->confirmationBlocked($this->ws, $early))->toBeFalse()
        ->and(exGates($this->ws))->toEqual([$prepaid => 'unsent', $early => 'allowed', $late => 'blocked']);
});

it('marks nothing with allow or during the trial', function (): void {
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    $allowed = exOrder($this->ws, 'A1', 'prepaid');
    expect(exGates($this->ws)[$allowed])->toBeNull();

    $trial = confirmationWorkspace('Trial Store', [], 'PNID-2');
    inboxAs($trial['owner']['headers'])->putJson('/v1/billing/overage', ['mode' => 'block'])->assertOk();
    $order = exOrder($trial['ws'], 'A2', 'prepaid');
    expect(exGates($trial['ws'])[$order])->toBeNull();
});

it('decides in three statements: the locked row, the count with the order counted, the decision', function (): void {
    $order = billOrder($this->ws, 'Q1');
    inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $order)->delete()); // its listener hasn't run yet
    $db = shardOf($this->ws);
    $db->flushQueryLog();
    $db->enableQueryLog();
    $blocked = app(BillingGate::class)->confirmationBlocked($this->ws, $order);
    $sql = collect($db->getQueryLog())->pluck('query');
    $db->disableQueryLog();

    $billing = $sql->filter(fn (string $q): bool => preg_match('/billing_(subscriptions|usage)/', $q) === 1)->values();
    expect($blocked)->toBeFalse()
        ->and($billing)->toHaveCount(3)
        ->and($billing[0])->toMatch('/from "billing_subscriptions".*for update/s')
        ->and($billing[1])->toStartWith('with ins as (insert into billing_usage')->toContain('on conflict do nothing returning counted_at')->toContain('select count(*) as n')
        ->and($billing[2])->toStartWith('update "billing_usage" set "gate"')
        // before: a separate insert and a read of the order's own counted_at
        ->and($sql->filter(fn (string $q): bool => str_contains($q, 'select "counted_at" from "billing_usage"'))->all())->toBe([])
        ->and(exGates($this->ws)[$order])->toBe('allowed');

    // the same order decided again (a redelivery): still counted once, the decision rewritten from the row
    expect(app(BillingGate::class)->confirmationBlocked($this->ws, $order))->toBeFalse()
        ->and(inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $order)->count()))->toBe(1);

    // allow stays lock-free and touches no billing table
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'allow'])->assertOk();
    $next = billOrder($this->ws, 'Q2');
    $db->flushQueryLog();
    $db->enableQueryLog();
    expect(app(BillingGate::class)->confirmationBlocked($this->ws, $next))->toBeFalse();
    $allow = collect($db->getQueryLog())->pluck('query')->implode("\n");
    $db->disableQueryLog();
    expect($allow)->not->toContain('for update')->not->toContain('billing_usage');
});

it('counts the store\'s history (an order not on the meter) after every undecided order', function (): void {
    $first = exOrder($this->ws, 'H1');
    inWs($this->ws, fn () => ConfirmationSettings::query()->update(['enabled' => false]));
    $pending = exOrder($this->ws, 'H2');
    inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $pending)->update(['gate' => null]));
    // placed 30 days before it entered Trik: the store's history, never on the meter
    $old = billOrder($this->ws, 'H3', 30);
    expect(inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $old)->exists()))->toBeFalse()
        ->and(app(BillingGate::class)->confirmationBlocked($this->ws, $old))->toBeTrue() // the bundle + the undecided one
        ->and(inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $old)->exists()))->toBeFalse()
        ->and(exGates($this->ws))->toEqual([$first => 'allowed', $pending => null]);
});

it('runs no wasted statement for a new COD order and writes no row version for an order already counted (follow-up 2026-12-22)', function (): void {
    exOrder($this->ws, 'W0');
    exOrder($this->ws, 'W0b'); // the bundle (1) and the cap (1) are used
    $db = shardOf($this->ws);
    $db->flushQueryLog();
    $db->enableQueryLog();
    $order = exOrder($this->ws, 'W1'); // the whole intake: the meter, the engine's decision, the listener after it
    $sql = collect($db->getQueryLog())->pluck('query');
    $db->disableQueryLog();

    // the engine decided it: the listener after the engine's sends no `update … where gate is null` that can't match
    expect(exGates($this->ws)[$order])->toBe('blocked')
        ->and($sql->filter(fn (string $q): bool => str_starts_with($q, 'update "billing_usage"'))->values()->all())
        ->toHaveCount(1) // the decision only
        ->and($sql->filter(fn (string $q): bool => str_starts_with($q, 'update "billing_usage"') && str_ends_with($q, '"gate" is null'))->all())->toBe([]);

    // a prepaid order (not sent) is still marked, in one statement
    $prepaid = exOrder($this->ws, 'W2', 'prepaid');
    expect(exGates($this->ws)[$prepaid])->toBe('unsent');

    // the decision again on the counted order (a redelivery): the meter's row isn't rewritten (same xmin), and the
    // decision, unchanged, isn't either
    $xmin = fn (): string => (string) inWs($this->ws, fn () => DB::scalar('select xmin::text from billing_usage where order_id = ?', [$order]));
    $before = $xmin();
    $db->flushQueryLog();
    $db->enableQueryLog();
    expect(app(BillingGate::class)->confirmationBlocked($this->ws, $order))->toBeTrue();
    $again = collect($db->getQueryLog())->pluck('query')->filter(fn (string $q): bool => preg_match('/billing_(subscriptions|usage)/', $q) === 1)->values();
    $db->disableQueryLog();
    expect($xmin())->toBe($before)
        ->and($again)->toHaveCount(3)
        ->and($again[1])->toContain('on conflict do nothing returning counted_at')->not->toContain('do update')
        ->and(exGates($this->ws)[$order])->toBe('blocked');
});

it('counts the orders before one already on the meter, and the store\'s history through the fallback read', function (): void {
    $first = billOrderInFlight($this->ws, 'S1');
    $second = billOrderInFlight($this->ws, 'S2');
    // both already counted: found by the read in the same statement; exactly one of them counts before the other
    $count = fn (string $id): int => inWs($this->ws, fn () => DB::transaction(fn () => app(UsageMeter::class)->recordAndCountBefore(
        $id, now()->subDay()->toImmutable(), now()->addMonth()->toImmutable())));
    expect($count($second) + $count($first))->toBe(1);

    // a store-history order (never on the meter): the fallback statement counts every undecided order
    $old = billOrder($this->ws, 'S3', 30);
    expect($count($old))->toBe(2)
        ->and(inWs($this->ws, fn () => DB::table('billing_usage')->where('order_id', $old)->exists()))->toBeFalse();
});
