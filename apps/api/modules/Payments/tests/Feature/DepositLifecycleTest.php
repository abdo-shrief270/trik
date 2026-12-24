<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Payments\Application\DepositMessages;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Application\Jobs\ExpireDeposit;
use Modules\Payments\Application\Jobs\RemindDeposit;
use Modules\Payments\Infrastructure\Gateways\FakeDepositGateway;
use Modules\Payments\Infrastructure\Models\Deposit;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;

/* A deposit's life (#191, #192): the gateway's webhook, expiry into the call queue, reminders, another shard. */
beforeEach(function (): void {
    config(['trik.features.deposits' => 'all', 'trik.features.deposit_links' => 'all', 'trik.features.call_queue' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
});

function askDeposit(array $headers, string $orderId, array $body = ['method' => 'link'], string $key = 'dep-1'): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/orders/{$orderId}/deposit", $body);
}

function gatewaySays(array $body): TestResponse
{
    $raw = json_encode($body, JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', '/webhooks/payments/fake', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeDepositGateway::sign($raw)], $raw);
}

it('takes a signed payment from the gateway once, with the right amount only', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-1')));
    $deposit = askDeposit($s['owner']['headers'], $order->id, ['method' => 'link', 'mode' => 'fixed', 'value' => 10000])->assertCreated()->json('data');

    // a forged signature, a wrong amount, an unknown deposit: nothing changes
    app('auth')->forgetGuards();
    test()->flushHeaders()->call('POST', '/webhooks/payments/fake', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => 'bad'], json_encode(['deposit_id' => $deposit['id'], 'status' => 'paid']))
        ->assertStatus(401);
    gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => 1, 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', false);
    gatewaySays(['deposit_id' => (string) Str::uuid7(), 'status' => 'paid'])->assertOk()->assertJsonPath('changed', false);
    gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'failed'])->assertOk()->assertJsonPath('changed', false);
    test()->postJson('/webhooks/payments/paymob', [])->assertNotFound(); // no such gateway yet

    gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => 10000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', true);
    gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => 10000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', false);

    $row = inWs($s['ws'], fn () => Order::query()->find($order->id));
    expect($row->deposit_status)->toBe('paid')->and($row->deposit_paid)->toBe(10000)->and($row->cod_amount)->toBe(85000);
});

it('tells the customer once that the paid deposit confirmed the order, inside the 24-hour window only', function (bool $wrote, string $reply, int $sent): void {
    $s = confirmationWorkspace('Deposit Store', ['confirmed_reply' => $reply]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-R')));
    if ($wrote) {
        deliver($s['number'], customerWrites('201012345678', 'تمام', 'wamid.W1'));
    }
    $deposit = askDeposit($s['owner']['headers'], $order->id)->assertCreated()->json('data');
    $told = fn (): int => inWs($s['ws'], fn (): int => DB::table('whatsapp_messages')->where('direction', 'out')->where('body->text->body', 'Confirmed, thank you')->count());

    foreach ([1, 2] as $delivery) { // the gateway tells twice
        gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => $deposit['amount'], 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', $delivery === 1);
    }
    expect(inWs($s['ws'], fn () => Order::query()->find($order->id)->status->value))->toBe('confirmed')->and($told())->toBe($sent);
})->with([
    'the customer wrote today' => [true, 'Confirmed, thank you', 1],
    'the window is closed' => [false, 'Confirmed, thank you', 0],
    'the shop has no such reply' => [true, '', 0],
]);

it('says nothing when the paid order still waits for something else', function (): void {
    $s = confirmationWorkspace('Deposit Store', ['confirmed_reply' => 'Confirmed, thank you']);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-A')));
    deliver($s['number'], customerWrites('201012345678', 'تمام', 'wamid.W2'));
    $deposit = askDeposit($s['owner']['headers'], $order->id)->assertCreated()->json('data');
    inWs($s['ws'], fn () => DB::table('orders_orders')->where('id', $order->id)->update(['address_needs_fix' => true]));
    gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => $deposit['amount'], 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', true);
    expect(inWs($s['ws'], fn (): int => DB::table('whatsapp_messages')->where('body->text->body', 'Confirmed, thank you')->count()))->toBe(0);
});

it('refuses the fake gateway in production', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-2')));
    $deposit = askDeposit($s['owner']['headers'], $order->id)->assertCreated()->json('data');
    $path = (string) parse_url($deposit['link_url'], PHP_URL_PATH);

    app()->detectEnvironment(fn () => 'production');
    try {
        gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid'])->assertNotFound();
        test()->get($path)->assertNotFound();
        askDeposit($s['owner']['headers'], $order->id, ['method' => 'link'], 'dep-2')->assertStatus(409);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('sends an unpaid deposit to the call queue when it expires, and reminds the customer halfway', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('E-1')));
    $deposit = askDeposit($s['owner']['headers'], $order->id, ['method' => 'manual'])->assertCreated()->json('data');

    $this->travel(13)->hours();
    inWs($s['ws'], fn () => (new RemindDeposit($deposit['id']))->handle(app(Deposits::class)));
    expect(inWs($s['ws'], fn () => DB::table('payments_deposits')->where('id', $deposit['id'])->value('reminded_at')))->not->toBeNull();

    $this->travel(12)->hours();
    inWs($s['ws'], fn () => (new ExpireDeposit($deposit['id']))->handle(app(Deposits::class)));
    inboxAs($s['owner']['headers'])->getJson("/v1/orders/{$order->id}/deposit")->assertOk()->assertJsonPath('data.status', 'expired');
    $row = inWs($s['ws'], fn () => Order::query()->find($order->id));
    expect($row->needs_call_reason)->toBe('deposit_expired')
        ->and($row->status->value)->toBe('awaiting_deposit')
        ->and(inWs($s['ws'], fn () => Call::query()->sole()->reason))->toBe('deposit_expired');

    // the customer pays late: an agent can still record it
    inboxAs($s['owner']['headers'])->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'wallet', 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])->assertOk();
    expect(inWs($s['ws'], fn () => Order::query()->find($order->id)->status->value))->toBe('confirmed');
});

it('cancels the open deposit when the order is cancelled', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('X-1')));
    askDeposit($s['owner']['headers'], $order->id, ['method' => 'manual'])->assertCreated();
    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$order->id}/cancel", ['reason_code' => 'changed_mind'])->assertOk();
    inboxAs($s['owner']['headers'])->getJson("/v1/orders/{$order->id}/deposit")->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('queues expiry and reminders from the tick inside each workspace', function (): void {
    config(['queue.default' => 'database']);
    $o = DB::connection('owner');
    $ids = ['ws' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'contact' => (string) Str::uuid7(), 'order' => (string) Str::uuid7(), 'dep' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => 'Tick', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $ids['ws'], 'organization_id' => $ids['org'], 'name' => 'Tick', 'slug' => 'tick-'.$ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('contacts_contacts')->insert(['id' => $ids['contact'], 'workspace_id' => $ids['ws'], 'phone' => '201012345678', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('orders_orders')->insert(['id' => $ids['order'], 'workspace_id' => $ids['ws'], 'contact_id' => $ids['contact'], 'source' => 'manual',
        'number' => '#T-1', 'status' => 'awaiting_deposit', 'total' => 1000, 'customer_phone' => '201012345678', 'placed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $o->table('payments_deposits')->insert(['id' => $ids['dep'], 'workspace_id' => $ids['ws'], 'order_id' => $ids['order'], 'customer_phone' => '201012345678',
        'amount' => 500, 'currency' => 'EGP', 'method' => 'manual', 'status' => 'requested', 'expires_at' => now()->subMinute(), 'created_at' => now()->subDay(), 'updated_at' => now()]);
    try {
        $this->artisan('payments:tick')->assertSuccessful();
        $mine = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
            ->filter(fn (array $p): bool => str_contains($p['data']['command'], $ids['dep']))->values();
        expect($mine)->toHaveCount(1)
            ->and($mine[0]['displayName'])->toBe(ExpireDeposit::class)
            ->and($mine[0]['workspace_id'] ?? null)->toBe($ids['ws']);
    } finally {
        $o->table('workspaces')->where('id', $ids['ws'])->delete();
        $o->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    }
});

it('finds a link payment for a workspace on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $order = inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder('S2-1')));
        $deposit = askDeposit($headers, $order->id, ['method' => 'link', 'mode' => 'fixed', 'value' => 5000])->assertCreated()->json('data');

        gatewaySays(['deposit_id' => $deposit['id'], 'status' => 'paid', 'amount' => 5000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('changed', true);
        expect(inWs($ws, fn () => shardOf($ws)->table('orders_orders')->where('id', $order->id)->value('deposit_status')))->toBe('paid')
            ->and(DB::connection('pgsql')->table('payments_deposits')->where('id', $deposit['id'])->exists())->toBeFalse();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});

it('refuses a received amount larger than the order, and keeps the deposit open', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-9')));
    askDeposit($s['owner']['headers'], $order->id, ['method' => 'manual', 'mode' => 'fixed', 'value' => 10000])->assertCreated();

    inboxAs($s['owner']['headers'])->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'wallet', 'amount' => 95001, 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.amount.0', fn ($m) => is_string($m));

    $row = inWs($s['ws'], fn () => Order::query()->find($order->id));
    expect($row->deposit_status)->toBe('requested')->and($row->cod_amount)->toBe(95000);
});

it('refuses to confirm an order held or asked for a deposit after it was read (the locked row decides)', function (): void {
    $s = confirmationWorkspace('Deposit Store');
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('G-10')));
    $stale = inWs($s['ws'], fn () => Order::query()->find($order->id));
    inWs($s['ws'], fn () => DB::table('orders_orders')->where('id', $order->id)->update(['held_at' => now(), 'hold_reason' => 'risk_hold']));

    expect(fn () => inWs($s['ws'], fn () => app(ManageOrder::class)->moveTo($stale, OrderStatus::Confirmed, null)))
        ->toThrow(Problem::class);
    expect(inWs($s['ws'], fn () => Order::query()->find($order->id)->status))->not->toBe(OrderStatus::Confirmed);

    inWs($s['ws'], fn () => DB::table('orders_orders')->where('id', $order->id)->update(['held_at' => null, 'deposit_status' => 'requested', 'deposit_due' => 1000]));
    $stale = inWs($s['ws'], fn () => Order::query()->find($order->id));
    $stale->deposit_status = null; // what an earlier read saw
    expect(fn () => inWs($s['ws'], fn () => app(ManageOrder::class)->moveTo($stale, OrderStatus::Confirmed, null)))
        ->toThrow(Problem::class);
});

it('writes the deposit in the customer\'s language and with the currency\'s digits', function (): void {
    $order = new OrderSnapshot('o', 'c', '#7', OrderStatus::Confirming, 'cod', '96551234567', 'Mona', 20000, 'KWD', false, codAmount: 20000);
    $text = fn (string $language): string => DepositMessages::text(
        new Deposit(['method' => 'manual', 'language' => $language, 'amount' => 5000, 'currency' => 'KWD', 'instructions' => 'x']), $order);
    expect($text('en'))->toContain('5 KWD')->toContain('15 KWD')->and($text('ar'))->toContain('5 د.ك')->toContain('15 د.ك');
});
