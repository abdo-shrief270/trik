<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\PaymentLinks;
use Modules\Payments\Infrastructure\Gateways\FakeGateway;
use Modules\Payments\Infrastructure\Gateways\PaymobGateway;
use Modules\Payments\Infrastructure\Models\Account;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\WorkspaceRole;

/* Payment links on the seller's own gateway account (#205, #215), the prepaid offer (#189), deposits through it (#191). */
beforeEach(function (): void {
    config(['trik.features.payment_links' => 'all', 'trik.features.deposits' => 'all', 'trik.features.deposit_links' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Pay Store');
    $this->h = $this->s['owner']['headers'];
});

function payConnect(array $headers, string $key = 'fake-pay-key', string $provider = 'fake', ?array $credentials = null): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'pa-'.uniqid()])->postJson('/v1/payments/accounts', ['provider' => $provider, 'credentials' => $credentials ?? ['api_key' => $key]]);
}

function payLink(array $headers, string $order, array $body = ['purpose' => 'order']): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'pl-'.uniqid()])->postJson("/v1/orders/{$order}/payment-links", $body);
}

/** The fake gateway's webhook to one account, signed with its secret. */
function paySays(string $account, string $secret, array $body): TestResponse
{
    $raw = json_encode($body, JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', "/webhooks/payments/fake/{$account}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeGateway::sign($raw, $secret)], $raw);
}

it('connects the seller\'s gateway account with encrypted credentials, once, and keeps it to the workspace', function (): void {
    payConnect($this->h, 'invalid-key')->assertUnprocessable()->assertJsonPath('code', 'invalid-credentials');
    payConnect($this->h, 'fail-down')->assertStatus(502)->assertJsonPath('code', 'gateway-unavailable');
    $res = payConnect($this->h)->assertCreated()->assertJsonPath('data.is_default', true)->assertJsonPath('data.provider', 'fake');
    $id = $res->json('data.id');
    expect($res->json('data.webhook_secret'))->toHaveLength(40)->and($res->json('data.webhook_url'))->toEndWith("/webhooks/payments/fake/{$id}");
    $raw = (array) inWs($this->s['ws'], fn () => DB::table('payments_accounts')->where('id', $id)->first());
    expect((string) $raw['credentials'])->not->toContain('fake-pay-key');
    payConnect($this->h)->assertConflict()->assertJsonPath('code', 'account-exists');
    inboxAs($this->h)->getJson('/v1/payments/accounts')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.webhook_secret')
        ->assertJsonPath('meta.gateways.0.key', 'fake');

    $agent = teammate($this->s['ws'], WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/payments/accounts')->assertForbidden();
    payConnect($agent['headers'])->assertForbidden();
    $other = ownerWithWorkspace('Other Pay');
    inboxAs($other['headers'])->deleteJson("/v1/payments/accounts/{$id}")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/payments/accounts/{$id}", ['label' => 'x'])->assertNotFound();
    config(['trik.features.payment_links' => 'none']);
    inboxAs($this->h)->getJson('/v1/payments/accounts')->assertNotFound();
});

it('makes a link for what the order owes, takes the signed payment once, and the order becomes prepaid (#215)', function (): void {
    $acct = payConnect($this->h);
    [$account, $secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PL-1')));
    $link = payLink($this->h, $order->id)->assertCreated()->assertJsonPath('data.amount', 95000)->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.purpose', 'order')->json('data');
    expect($link['url'])->toContain('/v1/pay/link/');
    payLink($this->h, $order->id)->assertConflict()->assertJsonPath('code', 'link-open');

    // forged and foreign events change nothing
    paySays($account, 'wrong', ['id' => 'e0', 'link_id' => $link['id'], 'type' => 'paid'])->assertStatus(401);
    paySays((string) Str::uuid7(), $secret, ['id' => 'e0', 'link_id' => $link['id'], 'type' => 'paid'])->assertNotFound();
    paySays($account, $secret, ['id' => 'e1', 'link_id' => $link['id'], 'type' => 'paid', 'amount' => 100, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'amount_mismatch');
    paySays($account, $secret, ['id' => 'e2', 'link_id' => $link['id'], 'type' => 'paid', 'amount' => 95000, 'currency' => 'USD'])->assertOk()->assertJsonPath('outcome', 'amount_mismatch');
    paySays($account, $secret, ['id' => 'e3', 'link_id' => (string) Str::uuid7(), 'type' => 'paid'])->assertOk()->assertJsonPath('outcome', 'unknown');
    paySays($account, $secret, ['id' => 'e4', 'link_id' => $link['id'], 'type' => 'failed'])->assertOk()->assertJsonPath('outcome', 'failed');
    expect(inWs($this->s['ws'], fn () => Order::query()->find($order->id)->payment_method))->toBe('cod');

    paySays($account, $secret, ['id' => 'e5', 'link_id' => $link['id'], 'type' => 'paid', 'transaction_id' => 'tx-1', 'amount' => 95000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'paid');
    paySays($account, $secret, ['id' => 'e5', 'link_id' => $link['id'], 'type' => 'paid', 'transaction_id' => 'tx-1', 'amount' => 95000])->assertOk()->assertJsonPath('outcome', 'duplicate');
    $paid = inWs($this->s['ws'], fn () => Order::query()->find($order->id));
    expect($paid->payment_method)->toBe('prepaid')->and($paid->cod_amount)->toBe(0)
        ->and(inWs($this->s['ws'], fn () => OrderEvent::query()->where('order_id', $order->id)->pluck('type')->all()))->toContain('payment_link_created', 'paid_online');
    inboxAs($this->h)->getJson("/v1/orders/{$order->id}/payment-links")->assertOk()->assertJsonPath('data.0.status', 'paid')->assertJsonPath('data.0.url', null);
    payLink($this->h, $order->id)->assertConflict()->assertJsonPath('code', 'nothing-to-pay');

    // a refund, in part then the rest, through the gateway (owners and admins only)
    $agent = teammate($this->s['ws'], WorkspaceRole::Agent);
    inboxAs([...$agent['headers'], 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund")->assertForbidden();
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund", ['amount' => 95001])->assertUnprocessable();
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund", ['amount' => 5000])->assertOk()->assertJsonPath('data.refunded_amount', 5000)->assertJsonPath('data.status', 'paid');
    // the gateway's own refund webhook for it doesn't count twice
    paySays($account, $secret, ['id' => 'r1', 'link_id' => $link['id'], 'type' => 'refunded', 'amount' => 5000])->assertOk();
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund")->assertOk()->assertJsonPath('data.refunded_amount', 95000)->assertJsonPath('data.status', 'refunded');
    expect(array_column(FakeGateway::refunds('tx-1'), 0))->toBe([5000, 90000]);
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund")->assertConflict()->assertJsonPath('code', 'not-refundable');

    // another workspace sees none of it, and its account's valid signature can't pay this link
    $other = ownerWithWorkspace('Other Pay');
    $theirs = payConnect($other['headers']);
    inboxAs($other['headers'])->getJson("/v1/orders/{$order->id}/payment-links")->assertNotFound();
    inboxAs([...$other['headers'], 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/payment-links/{$link['id']}/cancel")->assertNotFound();
    $o2 = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PL-2')));
    $l2 = payLink($this->h, $o2->id)->json('data.id');
    paySays($theirs->json('data.id'), $theirs->json('data.webhook_secret'), ['id' => 'x1', 'link_id' => $l2, 'type' => 'paid'])->assertOk()->assertJsonPath('outcome', 'unknown');
    expect(inWs($this->s['ws'], fn () => PaymentLink::query()->find($l2)->status))->toBe('open');
    inboxAs($this->h)->postJson("/v1/payment-links/{$l2}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('offers prepaid with the seller\'s discount, sends it in chat, and takes the discount off the order (#189)', function (): void {
    config(['trik.features.customer_pages' => 'none']); // the gateway's address, as before Trik's own page
    payConnect($this->h);
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PP-1')));
    payLink($this->h, $order->id, ['purpose' => 'prepaid'])->assertConflict()->assertJsonPath('code', 'prepaid-off');
    inboxAs($this->h)->putJson('/v1/payments/settings', ['prepaid' => ['enabled' => true, 'discount_type' => 'percent', 'discount_value' => 9000]])->assertUnprocessable();
    inboxAs($this->h)->putJson('/v1/payments/settings', ['prepaid' => ['enabled' => true, 'discount_type' => 'percent', 'discount_value' => 500], 'link_hours' => 12])->assertOk()
        ->assertJsonPath('data.prepaid', ['enabled' => true, 'on_confirm' => false, 'discount_type' => 'percent', 'discount_value' => 500]);
    deliver($this->s['number'], customerWrites()); // the window is open
    $link = payLink($this->h, $order->id, ['purpose' => 'prepaid', 'send' => true])->assertCreated()
        ->assertJsonPath('data.discount', 4750)->assertJsonPath('data.amount', 90250)->assertJsonPath('data.sent', true)->json('data');
    $text = (string) inWs($this->s['ws'], fn () => Message::query()->where('direction', 'out')->get()
        ->map(fn (Message $m): string => (string) ($m->body['text']['body'] ?? ''))->first(fn (string $t): bool => str_contains($t, $link['url'])));
    expect($text)->toContain('#PP-1')->toContain('47.50')->toContain('902.50')->toContain($link['url']);

    $acct = inWs($this->s['ws'], fn () => Account::query()->sole());
    inWs($this->s['ws'], fn () => app(PaymentLinks::class)->event($acct->id, 'fake', new GatewayEvent('p1', $link['id'], 'paid', 'tx-p', 90250, 'EGP')));
    $paid = inWs($this->s['ws'], fn () => Order::query()->find($order->id));
    expect($paid->total)->toBe(90250)->and($paid->discount)->toBe(4750)->and($paid->cod_amount)->toBe(0)->and($paid->payment_method)->toBe('prepaid');
});

it('offers prepaid on its own when an order is confirmed, if the seller turned that on', function (): void {
    payConnect($this->h);
    inboxAs($this->h)->putJson('/v1/payments/settings', ['prepaid' => ['enabled' => true, 'on_confirm' => true, 'discount_type' => 'fixed', 'discount_value' => 2000]])->assertOk();
    deliver($this->s['number'], customerWrites());
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PP-2')));
    inWs($this->s['ws'], fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Confirmed, null, 'agent'));
    $link = inWs($this->s['ws'], fn () => PaymentLink::query()->where('order_id', $order->id)->sole());
    expect($link->purpose)->toBe('prepaid')->and($link->discount)->toBe(2000)->and($link->amount)->toBe(93000)->and($link->sent_message_id)->not->toBeNull();

    // cancelling the order closes its open link
    inWs($this->s['ws'], fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Cancelled, null, 'agent'));
    expect(inWs($this->s['ws'], fn () => PaymentLink::query()->find($link->id)->status))->toBe('cancelled');
});

it('takes deposits through the seller\'s gateway account when one is connected (#191)', function (): void {
    $acct = payConnect($this->h);
    [$account, $secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('DP-1')));
    $deposit = inboxAs([...$this->h, 'Idempotency-Key' => 'dp1'])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link', 'mode' => 'fixed', 'value' => 10000])
        ->assertCreated()->json('data');
    $link = inWs($this->s['ws'], fn () => PaymentLink::query()->where('order_id', $order->id)->sole());
    expect($link->purpose)->toBe('deposit')->and($link->deposit_id)->toBe($deposit['id'])->and($link->amount)->toBe(10000)
        ->and($deposit['link_url'] ?? $deposit['link']['url'] ?? null)->toBe($link->url);

    paySays($account, $secret, ['id' => 'd1', 'link_id' => $link->id, 'type' => 'paid', 'transaction_id' => 'tx-d', 'amount' => 10000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'paid');
    inboxAs($this->h)->getJson("/v1/orders/{$order->id}/deposit")->assertOk()->assertJsonPath('data.status', 'paid');
    expect(inWs($this->s['ws'], fn () => Order::query()->find($order->id)->cod_amount))->toBe(85000);
});

it('closes the deposit\'s link once the team waived it or took it another way, and says so when it is paid all the same', function (string $how): void {
    $acct = payConnect($this->h);
    [$account, $secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('DP-2')));
    inboxAs([...$this->h, 'Idempotency-Key' => 'dp2'])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link', 'mode' => 'fixed', 'value' => 10000])->assertCreated();
    $link = fn (): PaymentLink => inWs($this->s['ws'], fn () => PaymentLink::query()->where('order_id', $order->id)->sole());
    expect($link()->status)->toBe('open');

    $how === 'waived'
        ? inboxAs($this->h)->postJson("/v1/orders/{$order->id}/deposit/waive", ['reason' => 'regular customer'])->assertOk()
        : inboxAs($this->h)->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'instapay', 'proof' => UploadedFile::fake()->image('p.png')], ['Accept' => 'application/json'])->assertOk();
    expect($link()->status)->toBe('cancelled'); // or the customer pays a second time, and nobody hears of it

    // the payment was already on its way at the gateway: the money moved, so the order says it
    paySays($account, $secret, ['id' => 'd2', 'link_id' => $link()->id, 'type' => 'paid', 'transaction_id' => 'tx-late', 'amount' => 10000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'ignored');
    expect(inWs($this->s['ws'], fn () => OrderEvent::query()->where('order_id', $order->id)->where('type', 'payment_on_closed_link')->count()))->toBe(1);
})->with(['waived', 'received']);

it('creates Paymob links and reads its HMAC-signed callbacks as its docs describe (HTTP fakes only: untested against the live API)', function (): void {
    config(['payments.paymob.enabled' => true, 'payments.paymob.base_url' => 'https://paymob.test']);
    Http::preventStrayRequests();
    Http::fake([
        'paymob.test/v1/intention/' => Http::response(['id' => 'pi_1', 'client_secret' => 'egy_csk_test_1'], 201),
        'paymob.test/api/acceptance/void_refund/refund' => Http::response(['id' => 9001, 'success' => true]),
    ]);
    $creds = ['secret_key' => 'egy_sk_test_0123456789', 'public_key' => 'egy_pk_test_1', 'integration_id' => '4567', 'hmac_secret' => 'HMACSECRET'];
    $acct = payConnect($this->h, provider: 'paymob', credentials: $creds)->assertCreated();
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PM-1')));
    $link = payLink($this->h, $order->id, ['purpose' => 'order', 'account_id' => $acct->json('data.id')])->assertCreated()->json('data');
    expect($link['url'])->toBe('https://paymob.test/unifiedcheckout/?publicKey=egy_pk_test_1&clientSecret=egy_csk_test_1');
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v1/intention/') && $r->hasHeader('Authorization', 'Token egy_sk_test_0123456789')
        && $r['amount'] === 95000 && $r['special_reference'] === $link['id'] && $r['payment_methods'] === [4567]
        && str_ends_with((string) $r['notification_url'], '/webhooks/payments/paymob/'.$acct->json('data.id')));

    $obj = ['id' => 777, 'amount_cents' => 95000, 'created_at' => '2026-12-17T10:00:00', 'currency' => 'EGP', 'error_occured' => false, 'has_parent_transaction' => false,
        'integration_id' => 4567, 'is_3d_secure' => true, 'is_auth' => false, 'is_capture' => false, 'is_refunded' => false, 'is_standalone_payment' => true, 'is_voided' => false,
        'order' => ['id' => 555, 'merchant_order_id' => $link['id']], 'owner' => 1, 'pending' => false, 'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'], 'success' => true];
    $call = function (array $obj, string $hmac) use ($acct): TestResponse {
        app('auth')->forgetGuards();

        return test()->flushHeaders()->call('POST', '/webhooks/payments/paymob/'.$acct->json('data.id').'?hmac='.$hmac, [], [], [],
            ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));
    };
    $call($obj, str_repeat('0', 128))->assertStatus(401);
    $forged = [...$obj, 'amount_cents' => 1];
    $call($forged, PaymobGateway::hmac($obj, 'HMACSECRET'))->assertStatus(401); // the HMAC covers the amount
    $call($obj, PaymobGateway::hmac($obj, 'HMACSECRET'))->assertOk()->assertJsonPath('outcome', 'paid');
    $call($obj, PaymobGateway::hmac($obj, 'HMACSECRET'))->assertOk()->assertJsonPath('outcome', 'duplicate');
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund", ['amount' => 1000])->assertOk()->assertJsonPath('data.refunded_amount', 1000);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/void_refund/refund') && $r['transaction_id'] === '777' && $r['amount_cents'] === 1000);

    // off: its webhooks stop
    config(['payments.paymob.enabled' => false]);
    $call($obj, PaymobGateway::hmac($obj, 'HMACSECRET'))->assertNotFound();
});

it('keeps gateway accounts and their webhooks working on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two Pay', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $acct = payConnect($headers)->assertCreated();
        $order = inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder('S2-PAY')));
        $link = payLink($headers, $order->id)->assertCreated()->json('data.id');
        paySays($acct->json('data.id'), $acct->json('data.webhook_secret'), ['id' => 's2', 'link_id' => $link, 'type' => 'paid', 'amount' => 95000, 'currency' => 'EGP'])
            ->assertOk()->assertJsonPath('outcome', 'paid');
        expect(inWs($ws, fn () => Order::query()->find($order->id)->payment_method))->toBe('prepaid');
    } finally {
        leaveSecondShard();
    }
})->skip(fn (): bool => ! secondShardIsConfigured(), 'needs the second shard (make replica-up, or CI)');

it('refunds a link once at a time, needs the amount and currency on a payment, and keeps one payable link per order (review of #579)', function (): void {
    $acct = payConnect($this->h);
    [$account, $secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    inboxAs($this->h)->putJson('/v1/payments/settings', ['prepaid' => ['enabled' => true, 'discount_type' => 'fixed', 'discount_value' => 10_000_000]])->assertOk();
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('RV-1')));

    // the whole amount and the prepaid offer are never open together: the customer could pay both
    $link = payLink($this->h, $order->id)->assertCreated()->json('data');
    payLink($this->h, $order->id, ['purpose' => 'prepaid'])->assertConflict()->assertJsonPath('code', 'link-open');
    inboxAs($this->h)->postJson("/v1/payment-links/{$link['id']}/cancel")->assertOk();
    // a fixed discount is at most half the amount
    $prepaid = payLink($this->h, $order->id, ['purpose' => 'prepaid'])->assertCreated()->assertJsonPath('data.discount', 47500)->assertJsonPath('data.amount', 47500)->json('data');

    // the customer still pays the cancelled page: not applied, but on the timeline for the team to refund
    paySays($account, $secret, ['id' => 'c1', 'link_id' => $link['id'], 'type' => 'paid', 'transaction_id' => 'tx-c', 'amount' => 95000, 'currency' => 'EGP'])
        ->assertOk()->assertJsonPath('outcome', 'ignored');
    expect(inWs($this->s['ws'], fn () => OrderEvent::query()->where('order_id', $order->id)->pluck('type')->all()))->toContain('payment_on_closed_link');

    // a signed event without the amount or the currency doesn't pay
    paySays($account, $secret, ['id' => 'n1', 'link_id' => $prepaid['id'], 'type' => 'paid', 'transaction_id' => 'tx-n'])->assertOk()->assertJsonPath('outcome', 'amount_mismatch');
    paySays($account, $secret, ['id' => 'n2', 'link_id' => $prepaid['id'], 'type' => 'paid', 'transaction_id' => 'tx-n', 'amount' => 47500])->assertOk()->assertJsonPath('outcome', 'amount_mismatch');
    paySays($account, $secret, ['id' => 'n3', 'link_id' => $prepaid['id'], 'type' => 'paid', 'transaction_id' => 'tx-n', 'amount' => 47500, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'paid');

    // a wrong gateway on a real account answers like an unknown account
    app('auth')->forgetGuards();
    $this->flushHeaders()->postJson("/webhooks/payments/paymob/{$account}", [])->assertNotFound()->assertJsonPath('code', 'unknown-account');

    // refunds need an Idempotency-Key, and a second refund while one is under way is refused (no double pay-back)
    inboxAs($this->h)->postJson("/v1/payment-links/{$prepaid['id']}/refund")->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    $lock = Cache::lock('payments:refund:'.$this->s['ws'].':'.$prepaid['id'], 60);
    expect($lock->get())->toBeTrue();
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$prepaid['id']}/refund")->assertConflict()->assertJsonPath('code', 'refund-in-progress');
    $lock->release();
    expect(FakeGateway::refunds('tx-n'))->toBe([]);
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$prepaid['id']}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');
    expect(array_column(FakeGateway::refunds('tx-n'), 0))->toBe([47500]);
});

it('counts a gateway\'s refunds from their running total: repeated, late and echoed callbacks never count twice', function (): void {
    $acct = payConnect($this->h);
    [$account, $secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('CR-1')));
    $link = payLink($this->h, $order->id)->assertCreated()->json('data');
    paySays($account, $secret, ['id' => 'p1', 'link_id' => $link['id'], 'type' => 'paid', 'transaction_id' => 'tx-g', 'amount' => 95000, 'currency' => 'EGP'])->assertOk()->assertJsonPath('outcome', 'paid');
    $refunded = fn (): array => inWs($this->s['ws'], fn () => PaymentLink::query()->find($link['id'])->only(['refunded_amount', 'status']));
    $says = fn (string $id, ?int $total): TestResponse => paySays($account, $secret, array_filter(['id' => $id, 'link_id' => $link['id'], 'type' => 'refunded', 'transaction_id' => 'tx-g', 'amount' => $total, 'currency' => 'EGP'], fn ($v) => $v !== null));

    $says('g1', 10000)->assertOk()->assertJsonPath('outcome', 'refunded');
    $says('g1', 10000)->assertOk()->assertJsonPath('outcome', 'duplicate'); // the same delivery again
    $says('g2', 10000)->assertOk()->assertJsonPath('outcome', 'ignored'); // another callback with the same total
    expect($refunded())->toBe(['refunded_amount' => 10000, 'status' => 'paid']);

    $says('g3', 30000)->assertOk()->assertJsonPath('outcome', 'refunded'); // a second refund of 20000: the total grew
    $says('g4', 10000)->assertOk()->assertJsonPath('outcome', 'ignored'); // the older total, arriving late
    expect($refunded())->toBe(['refunded_amount' => 30000, 'status' => 'paid']);

    // a refund through Trik adds to the total once; the gateway's webhook for it (the new total) doesn't add it again
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund", ['amount' => 5000])->assertOk()->assertJsonPath('data.refunded_amount', 35000);
    $says('g5', 35000)->assertOk()->assertJsonPath('outcome', 'ignored');
    expect($refunded())->toBe(['refunded_amount' => 35000, 'status' => 'paid']);

    // never more than was paid; a refund without an amount is all of it
    $says('g6', 10_000_000)->assertOk()->assertJsonPath('outcome', 'refunded');
    expect($refunded())->toBe(['refunded_amount' => 95000, 'status' => 'refunded']);
    $says('g7', null)->assertOk()->assertJsonPath('outcome', 'ignored');

    $timeline = inWs($this->s['ws'], fn () => OrderEvent::query()->where('order_id', $order->id)->where('type', 'payment_refunded')->get());
    expect($timeline->filter(fn (OrderEvent $e): bool => ($e->data['via'] ?? null) === 'gateway')->map(fn (OrderEvent $e): array => [$e->data['amount'], $e->data['total']])->values()->all())
        ->toEqualCanonicalizing([[10000, 10000], [20000, 30000], [60000, 95000]])
        ->and($timeline)->toHaveCount(4); // and Trik's own refund of 5000
});

it('reads Paymob\'s cumulative refunded amount once per total, even when its callback lands during Trik\'s refund (HTTP fakes only: untested against the live API)', function (): void {
    config(['payments.paymob.enabled' => true, 'payments.paymob.base_url' => 'https://paymob.test']);
    $this->duringRefund = null;
    $test = $this;
    Http::preventStrayRequests();
    Http::fake([
        'paymob.test/v1/intention/' => Http::response(['id' => 'pi_2', 'client_secret' => 'egy_csk_test_2'], 201),
        'paymob.test/api/acceptance/void_refund/refund' => function () use ($test) {
            if ($test->duringRefund instanceof Closure) {
                ($test->duringRefund)(); // Paymob calls back before it answers the refund request
            }

            return Http::response(['id' => 9002, 'success' => true]);
        },
    ]);
    $acct = payConnect($this->h, provider: 'paymob', credentials: ['secret_key' => 'egy_sk_test_0123456789', 'public_key' => 'egy_pk_test_1', 'integration_id' => '4567', 'hmac_secret' => 'HMACSECRET'])->assertCreated();
    $accountId = $acct->json('data.id');
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PM-R')));
    $link = payLink($this->h, $order->id, ['purpose' => 'order', 'account_id' => $accountId])->assertCreated()->json('data');

    $obj = ['id' => 888, 'amount_cents' => 95000, 'created_at' => '2026-12-17T10:00:00', 'currency' => 'EGP', 'error_occured' => false, 'has_parent_transaction' => false,
        'integration_id' => 4567, 'is_3d_secure' => true, 'is_auth' => false, 'is_capture' => false, 'is_refunded' => false, 'is_standalone_payment' => true, 'is_voided' => false,
        'order' => ['id' => 556, 'merchant_order_id' => $link['id']], 'owner' => 1, 'pending' => false, 'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'], 'success' => true,
        'refunded_amount_cents' => 0];
    $call = function (array $obj) use ($accountId): TestResponse {
        app('auth')->forgetGuards();

        return test()->flushHeaders()->call('POST', "/webhooks/payments/paymob/{$accountId}?hmac=".PaymobGateway::hmac($obj, 'HMACSECRET'), [], [], [],
            ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));
    };
    $refunded = fn (): array => inWs($this->s['ws'], fn () => PaymentLink::query()->find($link['id'])->only(['refunded_amount', 'status']));
    $call($obj)->assertOk()->assertJsonPath('outcome', 'paid');

    // the parsed event carries the running total, and its key includes it
    $parsed = app(PaymobGateway::class)->parseWebhook(inWs($this->s['ws'], fn () => Account::query()->findOrFail($accountId)->toAccount()),
        (string) json_encode(['obj' => [...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 20000]]), [], ['hmac' => PaymobGateway::hmac([...$obj, 'is_refunded' => true], 'HMACSECRET')]);
    expect([$parsed->type, $parsed->amount, $parsed->eventKey])->toBe([GatewayEvent::REFUNDED, 20000, '888:refunded:20000']);

    // two refunds made in Paymob's dashboard: 20000, then 30000 more (Paymob says 50000)
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 20000])->assertOk()->assertJsonPath('outcome', 'refunded');
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 20000])->assertOk()->assertJsonPath('outcome', 'duplicate');
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 50000])->assertOk()->assertJsonPath('outcome', 'refunded');
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => '20000'])->assertOk()->assertJsonPath('outcome', 'duplicate'); // late, as a string
    expect($refunded())->toBe(['refunded_amount' => 50000, 'status' => 'paid']);

    // a refund through Trik: Paymob's callback (total 60000) lands while the refund request is still open
    $this->duringRefund = fn () => app(PaymentLinks::class)->event($accountId, 'paymob', new GatewayEvent('888:refunded:60000', $link['id'], GatewayEvent::REFUNDED, '888', 60000, 'EGP'));
    inboxAs([...$this->h, 'Idempotency-Key' => 'rf-'.uniqid()])->postJson("/v1/payment-links/{$link['id']}/refund", ['amount' => 10000])->assertOk()->assertJsonPath('data.refunded_amount', 60000);
    $this->duringRefund = null;
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/void_refund/refund') && $r['transaction_id'] === '888' && $r['amount_cents'] === 10000);
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 60000])->assertOk()->assertJsonPath('outcome', 'duplicate');
    expect($refunded())->toBe(['refunded_amount' => 60000, 'status' => 'paid']);

    // a refund callback without its total is refused, never guessed (the unsigned total is capped at what was paid)
    $call([...array_diff_key($obj, ['refunded_amount_cents' => 1]), 'is_refunded' => true])->assertUnprocessable()->assertJsonPath('code', 'invalid-payload');
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => -5])->assertUnprocessable();
    $call([...$obj, 'is_refunded' => true, 'refunded_amount_cents' => 10_000_000])->assertOk()->assertJsonPath('outcome', 'refunded');
    expect($refunded())->toBe(['refunded_amount' => 95000, 'status' => 'refunded']);
});

it('reads a voided Paymob transaction as a full refund (HTTP fakes only: untested against the live API)', function (): void {
    config(['payments.paymob.enabled' => true, 'payments.paymob.base_url' => 'https://paymob.test']);
    Http::preventStrayRequests();
    Http::fake(['paymob.test/v1/intention/' => Http::response(['id' => 'pi_3', 'client_secret' => 'egy_csk_test_3'], 201)]);
    $acct = payConnect($this->h, provider: 'paymob', credentials: ['secret_key' => 'egy_sk_test_0123456789', 'public_key' => 'egy_pk_test_1', 'integration_id' => '4567', 'hmac_secret' => 'HMACSECRET'])->assertCreated();
    $accountId = $acct->json('data.id');
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PM-V')));
    $link = payLink($this->h, $order->id, ['purpose' => 'order', 'account_id' => $accountId])->assertCreated()->json('data');
    $obj = ['id' => 889, 'amount_cents' => 95000, 'currency' => 'EGP', 'is_refunded' => false, 'is_voided' => false, 'pending' => false, 'success' => true,
        'order' => ['id' => 557, 'merchant_order_id' => $link['id']]];
    $call = function (array $obj) use ($accountId): TestResponse {
        app('auth')->forgetGuards();

        return test()->flushHeaders()->call('POST', "/webhooks/payments/paymob/{$accountId}?hmac=".PaymobGateway::hmac($obj, 'HMACSECRET'), [], [], [],
            ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));
    };

    $call($obj)->assertOk()->assertJsonPath('outcome', 'paid');
    $call([...$obj, 'is_voided' => true])->assertOk()->assertJsonPath('outcome', 'refunded');
    $call([...$obj, 'is_voided' => true])->assertOk()->assertJsonPath('outcome', 'duplicate');
    expect(inWs($this->s['ws'], fn () => PaymentLink::query()->find($link['id'])->only(['refunded_amount', 'status'])))->toBe(['refunded_amount' => 95000, 'status' => 'refunded']);
});
