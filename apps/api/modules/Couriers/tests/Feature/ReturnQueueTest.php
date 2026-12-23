<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The returns queue (W9): the order and the customer in each row, filters by kind, reason and courier, and counts. */
beforeEach(function (): void {
    config(['trik.features.couriers' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Queue Store');
    $this->ws = $this->owner['workspace'];
    foreach ([['R1', 'return', 'size', 'bosta', 'requested'], ['R2', 'exchange', 'size', 'mylerz', 'approved'], ['R3', 'return', 'damaged', 'bosta', 'refunded'], ['R4', 'return', 'late', null, 'requested']] as [$number, $kind, $reason, $courier, $status]) {
        inWs($this->ws, function () use ($number, $kind, $reason, $courier, $status): void {
            $order = Order::factory()->delivered()->create(['number' => $number, 'customer_name' => "Customer {$number}", 'customer_phone' => '2010999900'.$number[1].'0', 'courier' => $courier, 'status' => OrderStatus::Delivered]);
            ReturnRequest::query()->create(['order_id' => $order->id, 'kind' => $kind, 'status' => $status, 'reason_code' => $reason, 'items' => [], 'photos' => []]);
        });
    }
});

function returnQueue(array $headers, string $query = ''): array
{
    return collect(inboxAs($headers)->getJson('/v1/returns?'.$query)->assertOk()->json('data'))->pluck('order_number')->sort()->values()->all();
}

it('names the order, the customer and the courier in each row, never the phone', function (): void {
    $res = inboxAs($this->owner['headers'])->getJson('/v1/returns')->assertOk();
    expect(collect($res->json('data'))->firstWhere('order_number', 'R1'))->toMatchArray(['customer_name' => 'Customer R1', 'courier' => 'bosta', 'kind' => 'return'])
        ->and($res->getContent())->not->toContain('2010999900');
});

it('filters by status, kind, reason and courier, and counts each under the others', function (): void {
    $h = $this->owner['headers'];
    expect(returnQueue($h, 'status=open'))->toBe(['R1', 'R2', 'R4'])
        ->and(returnQueue($h, 'status=refunded'))->toBe(['R3'])
        ->and(returnQueue($h, 'kind=exchange'))->toBe(['R2'])
        ->and(returnQueue($h, 'reason=size'))->toBe(['R1', 'R2'])
        ->and(returnQueue($h, 'courier=bosta'))->toBe(['R1', 'R3'])
        ->and(returnQueue($h, 'courier=bosta&reason=size'))->toBe(['R1']);

    $counts = inboxAs($h)->getJson('/v1/returns?status=open')->json('counts');
    expect($counts['open'])->toBe(3)->and($counts['status']['refunded'])->toBe(1) // its own filter doesn't empty it
        ->and($counts['kind'])->toBe(['return' => 2, 'exchange' => 1])
        ->and($counts['reason']['size'])->toBe(2)->and($counts['reason']['damaged'])->toBe(0)
        ->and($counts['courier'])->toBe([['courier' => 'bosta', 'count' => 1], ['courier' => 'mylerz', 'count' => 1]]);

    foreach (['courier=%FF', 'kind=gift', 'reason=x', 'status=nope'] as $bad) {
        inboxAs($h)->getJson('/v1/returns?'.$bad)->assertUnprocessable();
    }
    $other = ownerWithWorkspace('Other');
    expect(returnQueue($other['headers']))->toBe([])->and(inboxAs($other['headers'])->getJson('/v1/returns')->json('counts.open'))->toBe(0);
    inboxAs(teammate($this->ws, WorkspaceRole::Custom)['headers'])->getJson('/v1/returns')->assertForbidden();
});
