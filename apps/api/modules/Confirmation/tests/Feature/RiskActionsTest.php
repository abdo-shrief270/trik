<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\Workspaces\Domain\WorkspaceRole;

/*
 * Risk actions (#190) and deposits (#191, #192): the seller's thresholds on the refusal risk score hold an order, send it
 * to the call queue or ask for a deposit; the order can't be confirmed while held or while the deposit is due.
 * A first order scores 35 (Risk's baseline 20 + first order 15).
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.risk_actions' => 'all', 'trik.features.deposits' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.deposit_links' => 'none']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    Storage::fake('local');
});

function riskyStore(array $thresholds, array $more = []): array
{
    return confirmationWorkspace('Risky Store', ['risk_actions' => $thresholds, ...$more]);
}

function orderRow(string $ws, string $id): Order
{
    return inWs($ws, fn (): Order => Order::query()->findOrFail($id));
}

it('holds a risky order before anything is sent, puts it in the call queue, and refuses to confirm it until released', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => null, 'hold_at' => 30]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('H-1')));

    $row = orderRow($s['ws'], $order->id);
    expect($row->held_at)->not->toBeNull()
        ->and($row->hold_reason)->toBe('risk_hold')
        ->and($row->risk_action)->toBe('hold')
        ->and($row->needs_call_at)->not->toBeNull()
        ->and(inWs($s['ws'], fn () => Message::query()->count()))->toBe(0) // no WhatsApp for a held order
        ->and(inWs($s['ws'], fn () => Call::query()->sole()->reason))->toBe('risk_hold')
        ->and(inWs($s['ws'], fn () => ConfirmationRun::query()->sole()->status->value))->toBe('escalated');

    $api = inboxAs($s['owner']['headers'])->getJson("/v1/orders/{$order->id}")->assertOk();
    expect($api->json('data.hold.reason'))->toBe('risk_hold')
        ->and($api->json('data.risk_action'))->toBe('hold');

    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$order->id}/confirm")->assertStatus(409)->assertJsonPath('code', 'order-on-hold');

    // an agent may not release it; a supervisor may
    $agent = teammate($s['ws'], WorkspaceRole::Agent);
    inboxAs($agent['headers'])->postJson("/v1/orders/{$order->id}/hold/release", ['note' => 'x'])->assertForbidden();
    $boss = teammate($s['ws'], WorkspaceRole::Supervisor);
    inboxAs($boss['headers'])->postJson("/v1/orders/{$order->id}/hold/release", ['note' => 'called her, real order'])->assertOk()->assertJsonPath('data.hold', null);
    inboxAs($boss['headers'])->postJson("/v1/orders/{$order->id}/hold/release")->assertStatus(409)->assertJsonPath('code', 'order-not-held');

    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$order->id}/confirm")->assertOk();
    expect(orderRow($s['ws'], $order->id)->status->value)->toBe('confirmed')
        ->and(inWs($s['ws'], fn () => Call::query()->sole()->status))->toBe('done') // nobody needs to call any more
        ->and(inWs($s['ws'], fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $s['ws'])->where('action', 'orders.hold_released')->count()))->toBe(1);
});

it('sends a risky order straight to the call queue instead of WhatsApp', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => 30, 'hold_at' => 90]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('C-1')));

    $row = orderRow($s['ws'], $order->id);
    expect($row->risk_action)->toBe('call')
        ->and($row->held_at)->toBeNull()
        ->and($row->needs_call_at)->not->toBeNull()
        ->and(inWs($s['ws'], fn () => Message::query()->count()))->toBe(0)
        ->and(inWs($s['ws'], fn () => Call::query()->sole()->reason))->toBe('risk_call');
    expect(inboxAs($s['owner']['headers'])->getJson('/v1/orders/board?stage=needs_call')->json('data.0.id'))->toBe($order->id);
});

it('leaves orders outside its scope alone: prepaid orders, and workspaces without the flag', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => null, 'hold_at' => 1]);
    $prepaid = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('P-1', payment: 'prepaid')));
    expect(orderRow($s['ws'], $prepaid->id)->held_at)->toBeNull();

    config(['trik.features.risk_actions' => 'none']);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('P-2', phone: '01012345670')));
    $row = orderRow($s['ws'], $order->id);
    expect($row->held_at)->toBeNull()->and($row->risk_action)->toBeNull()
        ->and(inWs($s['ws'], fn () => Message::query()->where('contact_phone', '201012345670')->count()))->toBe(1); // the template, as before
});

it('asks for a deposit when the customer confirms, and confirms the order once an agent records the transfer', function (): void {
    $s = riskyStore(['deposit_at' => 30, 'call_at' => null, 'hold_at' => null],
        ['deposits' => ['mode' => 'percent', 'value' => 20, 'methods' => ['manual'], 'instructions' => 'InstaPay: shop@instapay', 'expiry_hours' => 24]]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('D-1')));
    $run = inWs($s['ws'], fn () => ConfirmationRun::query()->sole());
    expect(orderRow($s['ws'], $order->id)->risk_action)->toBe('deposit');

    tapButton($s['number'], "trik:c1:confirm:{$run->id}");

    $row = orderRow($s['ws'], $order->id);
    expect($row->status->value)->toBe('awaiting_deposit')
        ->and($row->deposit_status)->toBe('requested')
        ->and($row->deposit_due)->toBe(19000) // 20% of 950, in piastres
        ->and(inWs($s['ws'], fn () => $run->refresh()->outcome))->toBe('deposit_requested');
    $texts = inWs($s['ws'], fn () => Message::query()->where('type', 'text')->pluck('body')->map(fn ($b) => $b['text']['body'])->all());
    expect(implode("\n", $texts))->toContain('190')->toContain('InstaPay: shop@instapay');

    $h = $s['owner']['headers'];
    inboxAs($h)->postJson("/v1/orders/{$order->id}/confirm")->assertStatus(409)->assertJsonPath('code', 'deposit-required');
    inboxAs($h)->getJson("/v1/orders/{$order->id}/deposit")->assertOk()->assertJsonPath('data.status', 'requested')->assertJsonPath('data.amount.amount', 19000);

    // the proof must be an image, whatever its name says
    inboxAs($h)->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'instapay', 'proof' => UploadedFile::fake()->createWithContent('proof.png', '<?php echo 1;')], ['Accept' => 'application/json'])
        ->assertStatus(422);
    $agent = teammate($s['ws'], WorkspaceRole::ConfirmationAgent);
    inboxAs($agent['headers'])->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'instapay', 'note' => 'ref 123', 'proof' => UploadedFile::fake()->image('proof.png')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.status', 'paid');

    $row = orderRow($s['ws'], $order->id);
    expect($row->status->value)->toBe('confirmed')
        ->and($row->deposit_paid)->toBe(19000)
        ->and($row->cod_amount)->toBe(95000 - 19000);
    inboxAs($h)->get("/v1/orders/{$order->id}/deposit/proof")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    // a second time: nothing waits for a deposit
    inboxAs($agent['headers'])->post("/v1/orders/{$order->id}/deposit/received", ['via' => 'instapay', 'proof' => UploadedFile::fake()->image('p.png')], ['Accept' => 'application/json'])
        ->assertStatus(409)->assertJsonPath('code', 'deposit-not-open');
    expect(inWs($s['ws'], fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $s['ws'])->where('action', 'orders.deposit_received')->count()))->toBe(1);
});

it('lets an agent ask for a deposit, a supervisor waive it, and keeps other workspaces out', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => null, 'hold_at' => null]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('W-1')));
    $agent = teammate($s['ws'], WorkspaceRole::Agent);
    $ask = fn (array $headers, array $body = [], string $key = 'k-1') => inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/orders/{$order->id}/deposit", $body);

    $ask($agent['headers'], ['mode' => 'fixed', 'value' => 10000])->assertCreated()->assertJsonPath('data.amount.amount', 10000)->assertJsonPath('data.method', 'manual');
    $ask($agent['headers'], [], 'k-2')->assertStatus(409)->assertJsonPath('code', 'deposit-open');
    $ask($agent['headers'], ['method' => 'link'], 'k-3')->assertStatus(409); // already one open (and links are off here)

    // another workspace sees nothing
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/orders/{$order->id}/deposit")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/orders/{$order->id}/deposit/waive", ['reason' => 'x y'])->assertNotFound();
    inboxAs([...$other['headers'], 'Idempotency-Key' => 'o-1'])->postJson("/v1/orders/{$order->id}/deposit", [])->assertNotFound();

    inboxAs($agent['headers'])->postJson("/v1/orders/{$order->id}/deposit/waive", ['reason' => 'regular customer'])->assertForbidden();
    $boss = teammate($s['ws'], WorkspaceRole::Supervisor);
    inboxAs($boss['headers'])->postJson("/v1/orders/{$order->id}/deposit/waive", ['reason' => 'regular customer'])->assertOk()->assertJsonPath('data.status', 'waived');
    expect(orderRow($s['ws'], $order->id)->deposit_status)->toBe('waived');
    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$order->id}/confirm")->assertOk();
});

it('keeps deposit links behind their own flag, through the fake gateway only', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => null, 'hold_at' => null]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('L-1')));
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'l-1'])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link'])
        ->assertStatus(409)->assertJsonPath('code', 'links-unavailable');

    config(['trik.features.deposit_links' => 'all']);
    $deposit = inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'l-2'])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'link'])->assertCreated()->json('data');
    expect($deposit['link_url'])->toStartWith(rtrim((string) config('app.url'), '/').'/v1/pay/fake/');
    $path = (string) parse_url($deposit['link_url'], PHP_URL_PATH);

    test()->flushHeaders();
    app('auth')->forgetGuards();
    test()->get($path)->assertOk()->assertSee('Fake')->assertHeader('X-Robots-Tag');
    test()->post($path, ['result' => 'paid'])->assertOk();
    expect(orderRow($s['ws'], $order->id)->deposit_status)->toBe('paid');
    test()->get($path)->assertNotFound(); // a paid link is gone
    test()->get('/v1/pay/fake/'.str_repeat('a', 40))->assertNotFound();
});

it('validates the new settings and lets a supervisor change them', function (): void {
    $s = riskyStore(['deposit_at' => null, 'call_at' => null, 'hold_at' => null]);
    $put = fn (array $body, ?array $h = null) => inboxAs($h ?? $s['owner']['headers'])->putJson('/v1/confirmation/settings', $body);

    $put(['deposits' => ['mode' => 'percent', 'value' => 150]])->assertStatus(422);
    $put(['deposits' => ['mode' => 'fixed', 'value' => 50]])->assertStatus(422);
    $put(['deposits' => ['methods' => ['bitcoin']]])->assertStatus(422);
    $put(['upsell' => ['enabled' => true]])->assertStatus(422);
    $put(['upsell' => ['offers' => array_fill(0, 4, ['title' => 'x', 'price' => 100])]])->assertStatus(422);
    $put(['ladder' => ['quiet_hours' => '25:00-09:00']])->assertStatus(422);
    $put(['calls' => ['team_id' => (string) Str::uuid()]])->assertStatus(422);
    $put(['risk_actions' => ['hold_at' => 101]])->assertStatus(422);
    $put(['risk_actions' => ['forged' => 1]])->assertStatus(422);

    $boss = teammate($s['ws'], WorkspaceRole::Supervisor);
    $put(['ladder' => ['quiet_hours' => '22:00-09:00'], 'risk_actions' => ['call_at' => 60], 'calls' => ['max_attempts' => 4]], $boss['headers'])->assertOk()
        ->assertJsonPath('data.ladder.quiet_hours', '22:00-09:00')
        ->assertJsonPath('data.ladder.stop_on_reply', true)
        ->assertJsonPath('data.risk_actions.call_at', 60)
        ->assertJsonPath('data.calls.max_attempts', 4)
        ->assertJsonPath('data.calls.retry_minutes', 30);
    $put(['risk_actions' => ['call_at' => 60]], teammate($s['ws'], WorkspaceRole::Agent)['headers'])->assertForbidden();
});
