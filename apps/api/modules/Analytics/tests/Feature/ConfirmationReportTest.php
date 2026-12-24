<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.orders' => 'all']);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

/** A COD store order placed $minutesAgo minutes ago, with a usable address. */
function reportOrder(string $ws, string $id, int $minutesAgo): string
{
    return inWs($ws, function () use ($id, $minutesAgo): string {
        $orderId = app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345'.str_pad((string) (crc32($id) % 1000), 3, '0'), 'C',
            new Address(raw: 'x'), [new OrderItemInput('x', 1, 50000)], Carbon::now()->subMinutes($minutesAgo), paymentMethod: 'cod'))->id;
        DB::table('orders_orders')->where('id', $orderId)->update(['address_needs_fix' => false]);

        return $orderId;
    });
}

it('reports confirmation rate, speed, who confirmed and why orders were cancelled', function (): void {
    $ws = $this->ws;
    $o = [];
    foreach (['a1' => 30, 'a2' => 30, 'w1' => 30, 'a3' => 180, 'c1' => 30, 'c2' => 30, 'c3' => 30, 'c4' => 30, 'open' => 30] as $k => $ago) {
        $o[$k] = reportOrder($ws, $k.'-'.Str::random(4), $ago);
    }
    $manage = fn (string $id, OrderStatus $to, string $channel, ?CancelReason $code = null) => inWs($ws, fn () => app(ManageOrder::class)->moveById($id, $to, null, $channel, null, $code));
    $manage($o['a1'], OrderStatus::Confirmed, 'agent');
    $manage($o['a2'], OrderStatus::Confirmed, 'agent');
    $manage($o['a3'], OrderStatus::Confirmed, 'agent'); // three hours after it was placed
    $manage($o['w1'], OrderStatus::Confirmed, 'whatsapp');
    $manage($o['c3'], OrderStatus::Cancelled, 'whatsapp', CancelReason::CustomerCancelled); // what the engine does

    $as = fn () => test()->flushHeaders()->withHeaders($this->owner['headers']);
    $as()->postJson("/v1/orders/{$o['c1']}/cancel", ['reason_code' => 'wrong_address', 'reason' => 'نص العنوان ناقص'])->assertOk();
    $as()->postJson("/v1/orders/{$o['c2']}/cancel", ['reason_code' => 'teleported'])->assertUnprocessable()->assertJsonValidationErrors('reason_code');
    $as()->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/v1/confirmation/bulk', ['action' => 'cancel', 'order_ids' => [$o['c2']], 'reason_code' => 'duplicate'])->assertOk();
    $as()->postJson("/v1/orders/{$o['c4']}/cancel", [])->assertOk(); // no reason given

    $r = $as()->getJson('/v1/analytics/confirmation')->assertOk()->json('data');
    expect($r['totals'])->toBe(['placed' => 9, 'confirmed' => 4, 'cancelled' => 4, 'open' => 1])
        ->and($r['confirmation_rate'])->toBe(0.5)
        ->and($r['by_channel'])->toEqual(['agent' => 3, 'whatsapp' => 1])
        ->and($r['time_to_confirm']['within_hour_share'])->toBe(0.75)
        ->and($r['time_to_confirm']['median_minutes'])->toBeGreaterThan(29)->and($r['time_to_confirm']['p90_minutes'])->toBeGreaterThan(100);
    expect(collect($r['cancellation_reasons'])->pluck('count', 'code')->all())
        ->toEqual(['wrong_address' => 1, 'duplicate' => 1, 'customer_cancelled' => 1, 'unspecified' => 1]);
    expect(array_sum(array_column($r['daily'], 'placed')))->toBe(9);

    // another workspace sees none of it
    $other = ownerWithWorkspace('Nour');
    app('auth')->forgetGuards(); // the test client keeps the first user otherwise
    test()->flushHeaders()->withHeaders($other['headers'])->getJson('/v1/analytics/confirmation')->assertOk()
        ->assertJsonPath('data.totals.placed', 0)->assertJsonPath('data.confirmation_rate', null)
        ->assertSee('"by_channel":{}', false); // a map also when nobody confirmed anything
});

it('counts the engine\'s older "customer_cancelled" note as that reason', function (): void {
    $id = reportOrder($this->ws, 'old-1', 20);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($id, OrderStatus::Cancelled, null, 'whatsapp', 'customer_cancelled'));
    test()->flushHeaders()->withHeaders($this->owner['headers'])->getJson('/v1/analytics/confirmation')->assertOk()
        ->assertJsonPath('data.cancellation_reasons', [['code' => 'customer_cancelled', 'count' => 1]]);
});

it('takes a period in the shop\'s days, at most a year, for people who can see reports', function (): void {
    $h = fn () => test()->flushHeaders()->withHeaders($this->owner['headers']);
    $h()->getJson('/v1/analytics/confirmation?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonPath('data.from', '2026-11-01')->assertJsonPath('data.to', '2026-11-30');
    $h()->getJson('/v1/analytics/confirmation?from=2026-12-01&to=2026-11-01')->assertUnprocessable();
    $h()->getJson('/v1/analytics/confirmation?from=2024-01-01&to=2026-11-01')->assertUnprocessable();
    $h()->getJson('/v1/analytics/confirmation?from=yesterday')->assertUnprocessable();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeaders($agent['headers'])->getJson('/v1/analytics/confirmation')->assertForbidden();
});

it('counts the days of the shop\'s own time zone', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['timezone' => 'Asia/Dubai'], null);
    $id = reportOrder($this->ws, 'gulf-1', 1);
    inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $id)->update(['placed_at' => '2026-11-09 20:30:00+00'])); // 00:30 on the 10th in Dubai, 22:30 on the 9th in Cairo
    $day = fn (string $d) => inboxAs($this->owner['headers'])->getJson("/v1/analytics/confirmation?from={$d}&to={$d}")->assertOk()->assertJsonPath('data.timezone', 'Asia/Dubai');
    $day('2026-11-09')->assertJsonPath('data.totals.placed', 0);
    $day('2026-11-10')->assertJsonPath('data.totals.placed', 1);
});
