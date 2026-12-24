<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\RecordOrder;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Application\LinkMessages;
use Modules\Payments\Infrastructure\Gateways\FakeGateway;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;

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

/** The gateway says a link was paid, as its signed webhook would. */
function pagePaid(string $account, string $secret, string $event, string $linkId, int $amount): void
{
    $raw = json_encode(['id' => $event, 'link_id' => $linkId, 'type' => 'paid', 'transaction_id' => 'tx-'.$event, 'amount' => $amount, 'currency' => 'EGP'], JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();
    test()->flushHeaders()->call('POST', "/webhooks/payments/fake/{$account}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeGateway::sign($raw, $secret)], $raw)
        ->assertOk()->assertJsonPath('outcome', 'paid');
}

it('says what is left to pay at the door: before a deposit, after it, and once the rest was paid online too', function (): void {
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PD-1')));
    inboxAs([...$this->h, 'Idempotency-Key' => 'dp-'.uniqid()])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link', 'mode' => 'fixed', 'value' => 10000])->assertCreated();
    $link = inWs($this->s['ws'], fn () => PaymentLink::query()->where('order_id', $order->id)->sole());
    $url = '/v1/pay/'.Str::afterLast((string) $link->url, '/');
    app('auth')->forgetGuards();
    test()->flushHeaders()->getJson($url)->assertOk()->assertJsonPath('data.purpose', 'deposit')->assertJsonPath('data.order_total', 95000)->assertJsonPath('data.remaining_on_delivery', 85000);
    pagePaid($this->account, $this->secret, 'd1', $link->id, 10000);
    test()->flushHeaders()->getJson($url)->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.remaining_on_delivery', 85000);

    $rest = inboxAs([...$this->h, 'Idempotency-Key' => 'pl-'.uniqid()])->postJson("/v1/orders/{$order->id}/payment-links", ['purpose' => 'order'])->assertCreated()->json('data');
    pagePaid($this->account, $this->secret, 'r1', $rest['id'], 85000);
    test()->flushHeaders()->getJson($url)->assertOk()->assertJsonPath('data.remaining_on_delivery', 0);
});

it('shows the same total before and after a prepaid offer is paid', function (): void {
    inboxAs($this->h)->putJson('/v1/payments/settings', ['prepaid' => ['enabled' => true, 'discount_type' => 'fixed', 'discount_value' => 5000]])->assertOk();
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PO-1')));
    $link = inboxAs([...$this->h, 'Idempotency-Key' => 'pl-'.uniqid()])->postJson("/v1/orders/{$order->id}/payment-links", ['purpose' => 'prepaid'])->assertCreated()->json('data');
    $url = '/v1/pay/'.Str::afterLast((string) $link['url'], '/');
    $sums = ['order_total' => 95000, 'discount' => 5000, 'amount' => 90000, 'remaining_on_delivery' => 0];
    app('auth')->forgetGuards();
    expect(test()->flushHeaders()->getJson($url)->assertOk()->json('data'))->toMatchArray(['status' => 'open', ...$sums]);
    pagePaid($this->account, $this->secret, 'p1', $link['id'], 90000);
    expect(test()->flushHeaders()->getJson($url)->assertOk()->json('data'))->toMatchArray(['status' => 'paid', ...$sums]);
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

it('sends the customer Trik\'s own page, and the gateway\'s address when the page can\'t show the link', function (): void {
    config(['app.frontend_url' => 'https://app.example']);
    deliver($this->s['number'], customerWrites()); // the window is open
    $last = fn (): string => (string) inWs($this->s['ws'], fn () => Message::query()->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->first()?->body['text']['body']);
    $send = fn () => inboxAs($this->h)->postJson("/v1/payment-links/{$this->link['id']}/send")->assertOk();

    $send();
    expect($last())->toContain("https://app.example/pay/{$this->token}")->not->toContain($this->link['url']);
    app('auth')->forgetGuards();
    test()->flushHeaders()->getJson("/v1/pay/{$this->token}")->assertOk()->assertJsonPath('data.checkout_url', $this->link['url']);

    // the app key changed since: the same page
    $old = (string) config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
    $this->travel(1)->seconds();
    $send();
    expect($last())->toContain("/pay/{$this->token}");
    config(['app.key' => $old, 'app.previous_keys' => []]);

    // the pages are off, or an earlier release made the link (its token was never kept)
    config(['trik.features.customer_pages' => 'none']);
    $this->travel(1)->seconds();
    $send();
    expect($last())->toContain($this->link['url'])->not->toContain('app.example/pay');
    config(['trik.features.customer_pages' => 'all']);
    inWs($this->s['ws'], fn () => PaymentLink::query()->whereKey($this->link['id'])->update(['token_hash' => hash('sha256', Str::random(40))]));
    $this->travel(1)->seconds();
    $send();
    expect($last())->toContain($this->link['url'])->not->toContain('app.example/pay');
});

it('sends a deposit\'s own page with its message and its reminder', function (): void {
    config(['app.frontend_url' => 'https://app.example']);
    deliver($this->s['number'], customerWrites());
    $order = inWs($this->s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('PD-9')));
    $deposit = inboxAs([...$this->h, 'Idempotency-Key' => 'dp-'.uniqid()])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link', 'mode' => 'fixed', 'value' => 10000])->assertCreated()->json('data');
    $link = inWs($this->s['ws'], fn () => PaymentLink::query()->where('order_id', $order->id)->sole());
    $page = 'https://app.example/pay/'.Str::afterLast((string) $link->url, '/');
    $texts = fn () => inWs($this->s['ws'], fn () => Message::query()->where('direction', 'out')->get()->map(fn (Message $m): string => (string) ($m->body['text']['body'] ?? ''))->filter(fn (string $t): bool => str_contains($t, $page))->count());
    expect($texts())->toBe(1)->and($deposit['link_url'])->toBe($link->url); // the API still names the gateway's checkout
    inWs($this->s['ws'], fn () => app(Deposits::class)->remind($deposit['id']));
    expect($texts())->toBe(2);
});

it('writes a three-digit currency\'s amount in the message as it is', function (): void {
    $order = inWs($this->s['ws'], fn () => app(OrderReader::class)->find(PaymentLink::query()->findOrFail($this->link['id'])->order_id));
    $text = inWs($this->s['ws'], fn () => LinkMessages::text(PaymentLink::query()->findOrFail($this->link['id'])->forceFill(['amount' => 12_250, 'currency' => 'KWD']), $order));
    expect($text)->toContain('12.250 د.ك')->not->toContain('122.50');
});
