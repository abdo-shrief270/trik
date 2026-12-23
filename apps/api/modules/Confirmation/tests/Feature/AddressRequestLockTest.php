<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Application\AddressCapture;
use Modules\Confirmation\Infrastructure\Models\AddressRequest;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The order's address-request lock (#108 review follow-up): an agent's ask and the customer's Confirm on the same order
 * never both send, and a lock that stays taken is a short wait then 409 `address-request-busy`, never a 500.
 */

/** Another database session (as a concurrent request would be), on the workspace's shard. */
function lockSession(string $ws): Connection
{
    return DB::connection(app(Shards::class)->owner(app(ShardDirectory::class)->of($ws)));
}

function holdOrderLock(Connection $session, string $orderId): void
{
    $session->select('select pg_advisory_lock(hashtextextended(?, 0))', ['address-request:'.$orderId]);
}

function releaseOrderLock(Connection $session, string $orderId): void
{
    $session->select('select pg_advisory_unlock(hashtextextended(?, 0))', ['address-request:'.$orderId]);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    Sleep::fake();
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', [
        'enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar', 'escalate_after_minutes' => 60, 'address_capture' => true,
    ])->assertOk();
    $this->order = inWs($this->ws, fn (): Order => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'L-1', '#L-1', '01012345678', 'Mona',
        new Address(raw: 'جنب الجامع'), [new OrderItemInput('فستان', 1, 90000)], now(), shipping: 5000)));
    $this->session = lockSession($this->ws);
});

afterEach(function (): void {
    releaseOrderLock($this->session, $this->order->id);
});

it('answers an agent 409 address-request-busy after a short wait while the order is locked, then works once it is free', function (): void {
    deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI')); // the window is open
    holdOrderLock($this->session, $this->order->id);

    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'busy-1'])->postJson("/v1/orders/{$this->order->id}/address-request")
        ->assertConflict()->assertJsonPath('code', 'address-request-busy');
    Sleep::assertSleptTimes(AddressCapture::LOCK_ATTEMPTS - 1); // tried five times, backing off: 50, 100, 200, 400 ms
    inWs($this->ws, fn () => expect(AddressRequest::query()->count())->toBe(0)
        ->and(Message::query()->where('direction', 'out')->where('type', 'text')->count())->toBe(0));

    // a 4xx is not kept by Idempotency-Key: the same key goes through once the lock is free
    releaseOrderLock($this->session, $this->order->id);
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'busy-1'])->postJson("/v1/orders/{$this->order->id}/address-request")
        ->assertCreated()->assertJsonPath('data.trigger', 'agent');
});

it('hands the run to a person instead of failing when the customer taps Confirm while the order is locked', function (): void {
    $run = inWs($this->ws, fn (): ConfirmationRun => ConfirmationRun::query()->sole());
    holdOrderLock($this->session, $this->order->id);

    deliver($this->number, CloudApi::wrap('PNID-1', [
        'messages' => [['from' => '201012345678', 'id' => 'wamid.TAP', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'button', 'button' => ['text' => 'تأكيد', 'payload' => "trik:c1:confirm:{$run->id}"]]],
    ]));

    inWs($this->ws, function () use ($run): void {
        expect(AddressRequest::query()->count())->toBe(0)
            ->and($run->refresh()->status->value)->toBe('escalated')
            ->and(Order::query()->find($this->order->id)?->needs_call_reason)->toBe('address-request-busy');
    });
});

it("never lets another workspace's caller reach the order, locked or not", function (): void {
    holdOrderLock($this->session, $this->order->id);
    $other = ownerWithWorkspace('Other Store');
    inboxAs([...$other['headers'], 'Idempotency-Key' => 'x-1'])->postJson("/v1/orders/{$this->order->id}/address-request")->assertNotFound();
    Sleep::assertNeverSlept(); // a 404 before the lock is tried
});
