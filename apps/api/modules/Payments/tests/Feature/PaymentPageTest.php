<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Orders\Application\RecordOrder;
use Modules\Payments\Infrastructure\Gateways\FakeGateway;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

/*
 * The customer's payment page (A14, C2, C3): its state by the link's secret token only, nothing personal, and card
 * details never on Trik's pages (the gateway's own checkout address while open).
 */
beforeEach(function (): void {
    config(['trik.features.payment_links' => 'all', 'trik.features.deposits' => 'all', 'trik.features.deposit_links' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Page Store');
    $this->h = $this->s['owner']['headers'];
    $acct = inboxAs([...$this->h, 'Idempotency-Key' => 'pa-'.uniqid()])->postJson('/v1/payments/accounts', ['provider' => 'fake', 'credentials' => ['api_key' => 'fake-pay-key']]);
    [$this->account, $this->secret] = [$acct->json('data.id'), $acct->json('data.webhook_secret')];
    $this->order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PP-1')));
    $this->link = inboxAs([...$this->h, 'Idempotency-Key' => 'pl-'.uniqid()])->postJson("/v1/orders/{$this->order->id}/payment-links", ['purpose' => 'order'])->assertCreated()->json('data');
    $this->token = (string) Str::afterLast((string) $this->link['url'], '/');
});

it('shows an open link\'s summary, deadline and the gateway\'s checkout, and nothing personal', function (): void {
    app('auth')->forgetGuards();
    $res = test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertOk()
        ->assertJsonPath('data.status', 'open')->assertJsonPath('data.store', 'Page Store')->assertJsonPath('data.order_number', '#PP-1')
        ->assertJsonPath('data.amount', 95000)->assertJsonPath('data.currency', 'EGP')->assertJsonPath('data.remaining_on_delivery', 0)
        ->assertJsonPath('data.paid_at', null)->assertJsonPath('data.checkout_url', $this->link['url']);
    expect($res->headers->get('Cache-Control'))->toContain('no-store')
        ->and($res->getContent())->not->toContain('1012345678')->not->toContain('Mona')->not->toContain('التحرير')->not->toContain('فستان');
});

it('shows the paid time once paid, and an expired link as expired, without the checkout', function (): void {
    $raw = json_encode(['id' => 'e1', 'link_id' => $this->link['id'], 'type' => 'paid', 'transaction_id' => 'tx-p', 'amount' => 95000, 'currency' => 'EGP'], JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();
    test()->flushHeaders()->call('POST', "/webhooks/payments/fake/{$this->account}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeGateway::sign($raw, $this->secret)], $raw)->assertOk();
    $paid = test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.checkout_url', null)
        ->assertJsonPath('data.paid_amount', 95000);
    expect($paid->json('data.paid_at'))->toBeString();

    $o2 = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PP-2')));
    $l2 = inboxAs([...$this->h, 'Idempotency-Key' => 'pl-'.uniqid()])->postJson("/v1/orders/{$o2->id}/payment-links", ['purpose' => 'order'])->json('data');
    $this->travel(8)->days();
    app('auth')->forgetGuards();
    test()->flushHeaders()->getJson('/v1/pay/'.Str::afterLast((string) $l2['url'], '/'))->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonPath('data.checkout_url', null);
});

it('answers the same 404 for unknown, malformed, switched-off and suspended', function (): void {
    app('auth')->forgetGuards();
    test()->flushHeaders()->getJson('/v1/pay/'.Str::random(40))->assertNotFound();
    test()->flushHeaders()->getJson('/v1/pay/'.substr($this->token, 0, 39))->assertNotFound();
    test()->flushHeaders()->getJson('/v1/pay/'.substr($this->token, 0, 39).'-')->assertNotFound();
    config(['trik.features.payment_links' => 'none', 'trik.features.deposit_links' => 'none']);
    test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertNotFound();
    config(['trik.features.payment_links' => 'all']);
    test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertOk();
    Catalog::table('workspaces')->where('id', $this->s['ws'])->update(['suspended_at' => now()]);
    WorkspaceStatus::invalidate($this->s['ws']);
    test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertNotFound();
});
