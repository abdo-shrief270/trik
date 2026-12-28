<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Confirmation\Domain\LadderStep;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\BoardFilters;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/*
 * The confirmation board's numbers (W3, W4): risk bands and cities, the ladder on each row, today's deposits, "add to
 * call queue" in bulk, and the call queue by reason.
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.deposits' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Numbers Store');
    $this->ws = $this->s['ws'];
    $this->h = $this->s['owner']['headers'];
    foreach (['A' => [75, 'C'], 'B' => [55, 'C'], 'C' => [10, 'GZ'], 'D' => [null, null]] as $id => [$risk, $city]) {
        $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder("BN-{$id}", '0101111111'.ord($id) % 10)));
        inWs($this->ws, fn () => Order::query()->whereKey($order->id)->toBase()->update(['risk_score' => $risk, 'address' => json_encode(['raw' => 'x', 'governorate' => $city])]));
        $this->{'order'.$id} = $order->id;
    }
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
});

function bulkAs(array $headers, string $action, array $ids): TestResponse
{
    app(PermissionGate::class)->forget();

    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/confirmation/bulk', ['action' => $action, 'order_ids' => $ids]);
}

it('filters the board by risk band, relative to the seller\'s own limit', function (): void {
    $numbers = fn (string $query): array => collect(inboxAs($this->h)->getJson('/v1/orders/board?stage=awaiting_customer&'.$query)->assertOk()->json('data'))->pluck('number')->sort()->values()->all();
    // the default limit is 70: high from 70, medium from 50
    expect($numbers('risk=high'))->toBe(['#BN-A'])->and($numbers('risk=medium'))->toBe(['#BN-B'])->and($numbers('risk=low'))->toBe(['#BN-C'])
        ->and(inboxAs($this->h)->getJson('/v1/orders/board?risk=high')->json('counts.awaiting_customer'))->toBe(1);

    inboxAs($this->h)->putJson('/v1/risk/settings', ['threshold' => 50])->assertOk();
    inWs($this->ws, fn () => Order::query()->whereKey($this->orderB)->toBase()->update(['risk_score' => 55]));
    inWs($this->ws, fn () => Order::query()->whereKey($this->orderA)->toBase()->update(['risk_score' => 75]));
    expect($numbers('risk=high'))->toBe(['#BN-A', '#BN-B']);

    foreach (['risk=huge', 'risk=high,huge', 'risk=high,', 'governorate=C,XX', 'governorate=C,,GZ', 'governorate[]=C'] as $bad) {
        inboxAs($this->h)->getJson('/v1/orders/board?'.$bad)->assertUnprocessable();
    }
    config(['trik.features.risk' => 'none']);
    inboxAs($this->h)->getJson('/v1/orders/board?risk=high')->assertUnprocessable();
});

it('takes several bands and governorates, in the board and its export alike', function (): void {
    Storage::fake('local');
    Notification::fake();
    $all = ['#BN-A', '#BN-B', '#BN-C', '#BN-D'];
    foreach (['risk=high,low' => ['#BN-A', '#BN-C'], 'risk=high,medium' => ['#BN-A', '#BN-B'], 'risk=high,medium,low' => ['#BN-A', '#BN-B', '#BN-C'], 'governorate=C' => ['#BN-A', '#BN-B'],
        'governorate=C,GZ' => ['#BN-A', '#BN-B', '#BN-C'], 'governorate=none' => ['#BN-D'], 'governorate=GZ,none' => ['#BN-C', '#BN-D'], 'governorate=C,none&risk=low,medium' => ['#BN-B'], '' => $all] as $query => $expected) {
        $board = inboxAs($this->h)->getJson('/v1/orders/board?stage=awaiting_customer&'.$query)->assertOk();
        expect(collect($board->json('data'))->pluck('number')->sort()->values()->all())->toBe($expected)
            ->and($board->json('counts.awaiting_customer'))->toBe(count($expected));

        parse_str($query, $filters);
        config(['orders.exports.per_day' => 50]);
        $id = inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/orders/exports', ['kind' => 'board', 'stage' => 'awaiting_customer', ...$filters])->assertStatus(202)->json('data.id');
        $csv = inboxAs($this->h)->get("/v1/orders/exports/{$id}/download")->assertOk()->streamedContent();
        expect(array_values(array_filter($all, fn (string $n): bool => str_contains($csv, $n))))->toBe($expected);
    }
});

it('still builds a board export asked for before the filters took several values', function (): void {
    $rows = fn (array $stored): array => inWs($this->ws, fn () => app(BoardFilters::class)->apply(Order::query(), $stored)->orderBy('number')->pluck('number')->all());
    expect($rows(['governorate' => 'C', 'risk' => [70, null]]))->toBe(['#BN-A'])
        ->and($rows(['risk' => [null, 50]]))->toBe(['#BN-C']);
});

it('sums up the open orders by band and city, and today\'s deposits', function (): void {
    inWs($this->ws, function (): void {
        $row = fn (string $order, string $status, mixed $paidAt, ?int $received): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'order_id' => $order, 'customer_phone' => '201', 'amount' => 20000,
            'currency' => 'EGP', 'method' => 'manual', 'status' => $status, 'paid_at' => $paidAt, 'received_amount' => $received, 'created_at' => now(), 'updated_at' => now()];
        DB::table('payments_deposits')->insert([$row($this->orderA, 'paid', now(), 15000), $row($this->orderB, 'paid', now(), null), $row($this->orderC, 'paid', now()->subDays(2), 9000), $row($this->orderD, 'requested', null, null)]);
    });
    $data = inboxAs($this->agent['headers'])->getJson('/v1/confirmation/summary')->assertOk()->json('data');
    expect($data['open'])->toBe(4)
        ->and($data['risk'])->toBe(['high' => 1, 'medium' => 1, 'low' => 1, 'unscored' => 1])
        ->and($data['risk_bands'])->toBe(['high_from' => 70, 'medium_from' => 50])
        ->and($data['governorates'][0])->toBe(['code' => 'C', 'count' => 2])
        ->and($data['governorates'])->toHaveCount(3)->toContain(['code' => null, 'count' => 1])
        ->and($data['deposits_today'])->toBe([['amount' => 35000, 'currency' => 'EGP', 'orders' => 2]]);

    config(['trik.features.risk' => 'none', 'trik.features.deposits' => 'none']);
    $off = inboxAs($this->h)->getJson('/v1/confirmation/summary')->assertOk()->json('data');
    expect($off['risk'])->toBeNull()->and($off['risk_bands'])->toBeNull()->and($off['deposits_today'])->toBeNull()->and($off['open'])->toBe(4);

    $empty = ownerWithWorkspace('Empty');
    expect(inboxAs($empty['headers'])->getJson('/v1/confirmation/summary')->assertOk()->json('data'))->toMatchArray(['open' => 0, 'governorates' => []]);
    inboxAs(teammate($this->ws, WorkspaceRole::Custom)['headers'])->getJson('/v1/confirmation/summary')->assertForbidden();
});

it('shows where each order is on the ladder, in one query for the page', function (): void {
    inWs($this->ws, fn () => ConfirmationRun::query()->where('order_id', $this->orderB)->update(['reminders_sent' => 1]));
    bulkAs($this->h, 'call', [$this->orderC])->assertOk();
    $rows = fn (string $stage): array => collect(inboxAs($this->h)->getJson("/v1/orders/board?stage={$stage}")->assertOk()->json('data'))->pluck('ladder', 'number')->all();

    $waiting = $rows('awaiting_customer');
    expect($waiting['#BN-A'])->toMatchArray(['step' => 'whatsapp', 'status' => 'sent', 'messages_sent' => 1, 'reminders_sent' => 0, 'max_reminders' => 1])
        ->and($waiting['#BN-A']['next_at'])->not->toBeNull()
        ->and($waiting['#BN-B']['step'])->toBe('reminder')
        ->and($rows('needs_call')['#BN-C'])->toMatchArray(['step' => 'call', 'status' => 'escalated', 'reason' => 'team_request']);

    // an order from before the engine was on has no ladder
    $old = inWs($this->ws, fn () => Order::factory()->create(['number' => 'OLD', 'placed_at' => now()]));
    expect($rows('new'))->toBe(['OLD' => null]);
});

it('names every step', function (): void {
    expect(LadderStep::of(RunStatus::Resolved, 'deposit_requested', false, false, 0))->toBe(LadderStep::Deposit)
        ->and(LadderStep::of(RunStatus::Resolved, 'confirmed', false, false, 0))->toBe(LadderStep::Done)
        ->and(LadderStep::of(RunStatus::Escalated, 'not_on_whatsapp', false, true, 0))->toBe(LadderStep::Sms)
        ->and(LadderStep::of(RunStatus::Escalated, 'no_reply', true, true, 1))->toBe(LadderStep::Call)
        ->and(LadderStep::of(RunStatus::Failed, 'no_number', false, false, 0))->toBe(LadderStep::Stopped)
        ->and(LadderStep::of(null, '', false, false, 0))->toBe(LadderStep::Stopped);
});

it('puts orders in the call queue in bulk, stopping their reminders', function (): void {
    $done = inWs($this->ws, fn () => Order::factory()->confirmed()->create(['placed_at' => now()]));
    $theirs = ownerWithWorkspace('Theirs');
    $foreign = inWs($theirs['workspace'], fn () => Order::factory()->create());

    $results = collect(bulkAs($this->agent['headers'], 'call', [$this->orderA, $done->id, $foreign->id])->assertOk()->json('data'))->pluck('result', 'order_id')->all();
    expect($results)->toBe([$this->orderA => 'queued', $done->id => 'skipped', $foreign->id => 'not_found']);
    $call = inWs($this->ws, fn () => Call::query()->where('order_id', $this->orderA)->sole());
    expect($call->reason)->toBe('team_request')->and($call->status)->toBe('queued')
        ->and(inWs($this->ws, fn () => ConfirmationRun::query()->where('order_id', $this->orderA)->sole()->next_action_at))->toBeNull();

    // again: it has its call already
    expect(bulkAs($this->h, 'call', [$this->orderA])->json('data.0.result'))->toBe('skipped')
        ->and(inWs($this->ws, fn () => Call::query()->where('order_id', $this->orderA)->count()))->toBe(1);

    bulkAs(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'], 'call', [$this->orderB])->assertForbidden();
    config(['trik.features.call_queue' => 'none']);
    bulkAs($this->h, 'call', [$this->orderB])->assertUnprocessable();
});

it('filters the call queue by reason, with the counts of the whole scope', function (): void {
    bulkAs($this->h, 'call', [$this->orderA, $this->orderB, $this->orderC])->assertOk();
    inWs($this->ws, fn () => Call::query()->where('order_id', $this->orderC)->update(['reason' => 'no_reply']));

    $all = inboxAs($this->h)->getJson('/v1/calls?scope=all')->assertOk();
    expect($all->json('data'))->toHaveCount(3)->and($all->json('meta.reasons'))->toBe(['team_request' => 2, 'no_reply' => 1]);
    $one = inboxAs($this->h)->getJson('/v1/calls?scope=all&reason=no_reply')->assertOk();
    expect($one->json('data'))->toHaveCount(1)->and($one->json('data.0.order.id'))->toBe($this->orderC)
        ->and($one->json('meta.reasons'))->toBe(['team_request' => 2, 'no_reply' => 1])->and($one->json('meta.open'))->toBe(3);
    expect(inboxAs($this->h)->getJson('/v1/calls?scope=all&reason=no_reply,team_request')->json('data'))->toHaveCount(3)
        ->and(inboxAs($this->h)->getJson('/v1/calls?scope=all&reason=other')->assertOk()->json('data'))->toBe([]);
    inboxAs($this->h)->getJson('/v1/calls?reason='.urlencode("x' or 1=1"))->assertUnprocessable();
    // an empty queue still answers with an object
    $other = ownerWithWorkspace('Empty');
    expect(inboxAs($other['headers'])->getJson('/v1/calls')->assertOk()->getContent())->toContain('"reasons":{}');
});
