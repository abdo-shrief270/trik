<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Application\UsageMeter;
use Modules\Orders\Application\Events\OrderChanged;

require_once __DIR__.'/../BillingHelpers.php';

/* The usage meter (#152, ADR 0007): processed orders, each counted once by id, whatever the source. */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all']);
    $this->seller = ownerWithWorkspace('Meter Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

it('counts each new order once, by id, however often the store sends it', function (): void {
    billOrder($this->ws, 'A');
    billOrder($this->ws, 'A'); // the same store order again (an update, a redelivered webhook)
    billOrder($this->ws, 'B');
    $usage = inboxAs($this->h)->getJson('/v1/billing/usage')->assertOk()->json('data');
    expect($usage)->toMatchArray(['trial' => true, 'used' => 2, 'included' => 100, 'remaining' => 98, 'overage_orders' => 0, 'overage_amount' => 0, 'timezone' => 'Africa/Cairo'])
        ->and(array_sum(array_column($usage['by_day'], 'orders')))->toBe(2)
        ->and(collect($usage['by_day'])->last()['date'])->toBe(now()->setTimezone('Africa/Cairo')->toDateString());
});

it('leaves a store\'s history out, and lets the reconcile count what an event missed, idempotently', function (): void {
    billOrder($this->ws, 'OLD', placedDaysAgo: 30); // the backfill's 90 days
    billOrder($this->ws, 'RECENT', placedDaysAgo: 3);
    Event::fake([OrderChanged::class]); // the listener misses these
    billOrder($this->ws, 'LOST-1');
    billOrder($this->ws, 'LOST-2');

    $count = fn (): int => inWs($this->ws, fn (): int => app(UsageMeter::class)->count(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()));
    expect($count())->toBe(1);
    $added = inWs($this->ws, fn (): int => app(UsageMeter::class)->reconcile(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()));
    expect($added)->toBe(2)->and($count())->toBe(3);
    expect(inWs($this->ws, fn (): int => app(UsageMeter::class)->reconcile(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay())))->toBe(0);
});

it('keeps a counted order counted when it is cancelled, and counts nothing of another workspace', function (): void {
    $id = billOrder($this->ws, 'A');
    $other = ownerWithWorkspace('Other');
    billOrder($other['workspace'], 'Z');
    inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $id)->update(['status' => 'cancelled']));
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data.used'))->toBe(1)
        ->and(inboxAs($other['headers'])->getJson('/v1/billing/usage')->json('data.used'))->toBe(1);
});

it('reconciles the period before billing it, so a missed order is still billed', function (): void {
    config(['sanctum.expiration' => null]);
    setPlan('starter', ['included_orders' => 0]);
    billActiveFor($this->h);
    Event::fake([OrderChanged::class]);
    billOrder($this->ws, 'MISSED');
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data.used'))->toBe(0);
    $this->travel(1)->months();
    billCycle($this->ws);
    $invoice = inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0');
    expect($invoice['lines'][1])->toMatchArray(['type' => 'overage', 'quantity' => 1]);
});

function billActiveFor(array $h): void
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
}
