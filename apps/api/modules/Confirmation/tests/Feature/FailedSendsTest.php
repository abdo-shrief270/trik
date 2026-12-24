<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Confirmation\Application\LabSetup;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Application\WorkspaceLocale;

/*
 * A confirmation that can't go out reaches a person with its reason, whatever the ladder's flag says: at once when the
 * customer's number is the trouble; when the shop's own number, template or account is (every order at the same time), the
 * ladder's own schedule tries again first, and the order joins "Needs a call" when an unanswered one would.
 */
beforeEach(function (): void {
    config(['trik.features.confirmation_ladder' => 'none', 'trik.features.call_queue' => 'all', 'trik.features.order_checks' => 'none', 'trik.features.risk' => 'none']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Outage Store'); // a reminder after 60 minutes, a person 60 later
    $this->ws = $this->s['ws'];
});

function failOrder(string $ws, string $id = 'F-1', string $phone = '01012345678'): ConfirmationRun
{
    $order = inWs($ws, fn () => app(RecordOrder::class)->handle(powerupOrder($id, phone: $phone)));

    return inWs($ws, fn (): ConfirmationRun => ConfirmationRun::query()->where('order_id', $order->id)->sole());
}

function failOrderRow(string $ws, ConfirmationRun $run): Order
{
    return inWs($ws, fn (): Order => Order::query()->findOrFail($run->order_id));
}

function failTick(string $ws, ConfirmationRun $run): ConfirmationRun
{
    inWs($ws, fn () => app(ConfirmationEngine::class)->advance($run->id));

    return inWs($ws, fn (): ConfirmationRun => $run->refresh());
}

/** The run's last message is with WhatsApp under this id. */
function failSent(string $ws, ConfirmationRun $run, string $wamid): void
{
    inWs($ws, fn () => Message::query()->whereKey($run->refresh()->last_message_id)->update(['provider_message_id' => $wamid, 'status' => 'sent', 'sent_at' => now()]));
}

/** @return array<string, mixed> WhatsApp's "failed" for a message, with this error code */
function failedStatus(string $wamid, int $code): array
{
    return CloudApi::wrap('PNID-1', ['statuses' => [['id' => $wamid, 'status' => 'failed', 'timestamp' => (string) time(), 'recipient_id' => '201012345678', 'errors' => [['code' => $code, 'title' => 'x']]]]]);
}

function failNumber(string $ws, string $status): void
{
    inWs($ws, fn () => WhatsAppNumber::query()->update(['status' => $status]));
}

function failCalls(string $ws): int
{
    return inWs($ws, fn (): int => DB::table('orders_events')->where('type', 'needs_call')->count());
}

it('sends the order to a person at once, with the reason, when the customer is not on WhatsApp', function (): void {
    $run = failOrder($this->ws);
    failSent($this->ws, $run, 'wamid.F1');

    deliver($this->s['number'], CloudApi::status('wamid.F1', 'failed')); // 131026
    deliver($this->s['number'], CloudApi::status('wamid.F1', 'failed')); // told twice

    expect(failOrderRow($this->ws, $run)->needs_call_reason)->toBe('not_on_whatsapp')
        ->and(inWs($this->ws, fn () => $run->refresh()->status->value))->toBe('escalated')
        ->and(inWs($this->ws, fn () => Call::query()->sole()->reason))->toBe('not_on_whatsapp')
        ->and(failCalls($this->ws))->toBe(1);
});

it("keeps to the ladder when the shop's own account is the trouble, then says the message never went out", function (): void {
    $run = failOrder($this->ws);
    failSent($this->ws, $run, 'wamid.F2');
    deliver($this->s['number'], failedStatus('wamid.F2', 131042)); // the shop's payment method at Meta

    expect(failOrderRow($this->ws, $run)->needs_call_at)->toBeNull() // nobody is flooded: the reminder tries again
        ->and(inWs($this->ws, fn () => DB::table('orders_events')->where('type', 'confirmation_failed')->count()))->toBe(1);

    $this->travel(61)->minutes();
    expect(failTick($this->ws, $run)->messages_sent)->toBe(2);
    failSent($this->ws, $run, 'wamid.F3');
    deliver($this->s['number'], failedStatus('wamid.F3', 131042));
    $this->travel(61)->minutes();
    failTick($this->ws, $run);
    failTick($this->ws, $run);

    expect(failOrderRow($this->ws, $run)->needs_call_reason)->toBe('send_failed')->and(failCalls($this->ws))->toBe(1);
});

it('says nobody replied when a message did reach the customer', function (): void {
    $run = failOrder($this->ws);
    failSent($this->ws, $run, 'wamid.F4');
    $this->travel(61)->minutes();
    failTick($this->ws, $run);
    failSent($this->ws, $run, 'wamid.F5');
    deliver($this->s['number'], failedStatus('wamid.F5', 131042));
    $this->travel(61)->minutes();
    failTick($this->ws, $run);

    expect(failOrderRow($this->ws, $run)->needs_call_reason)->toBe('no_reply');
});

it('waits for a message that is still being sent before it reminds or gives up', function (): void {
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['reminder_after_minutes' => 30])->assertOk();
    $run = failOrder($this->ws); // queued: the send job is trying again
    $this->travel(31)->minutes();
    expect(failTick($this->ws, $run))->messages_sent->toBe(1)->status->value->toBe('sent')->next_action_at->isFuture()->toBeTrue();

    $this->travel(11)->minutes();
    failSent($this->ws, $run, 'wamid.F6');
    expect(failTick($this->ws, $run)->reminders_sent)->toBe(0); // it went out only now: the customer gets their time

    $this->travel(31)->minutes();
    expect(failTick($this->ws, $run)->reminders_sent)->toBe(1);
});

it('does not wait for ever for a message the queue lost', function (): void {
    $run = failOrder($this->ws);
    $this->travel(5)->hours();
    expect(failTick($this->ws, $run)->reminders_sent)->toBe(1);

    $this->travel(2)->hours(); // neither ever left: the customer didn't fail to reply
    failTick($this->ws, $run);
    expect(failOrderRow($this->ws, $run)->needs_call_reason)->toBe('send_failed');
});

it('sends the first message once the number is back', function (): void {
    failNumber($this->ws, 'disconnected');
    $run = failOrder($this->ws);
    expect(failOrderRow($this->ws, $run))->needs_call_at->toBeNull()->status->value->toBe('new')
        ->and(inWs($this->ws, fn () => $run->refresh()->status->value))->toBe('pending');

    failNumber($this->ws, 'active');
    $this->travel(31)->minutes();
    failTick($this->ws, $run);
    expect(failOrderRow($this->ws, $run)->status->value)->toBe('confirming')->and($run->messages_sent)->toBe(1);
});

it('hands the order to a person, once, when the shop still has no number', function (): void {
    failNumber($this->ws, 'disconnected');
    $run = failOrder($this->ws);
    foreach (range(1, 6) as $i) {
        $this->travel(31)->minutes();
        failTick($this->ws, $run);
    }

    expect(failOrderRow($this->ws, $run))->needs_call_reason->toBe('no_number')
        ->and(inWs($this->ws, fn () => $run->refresh()))->status->value->toBe('escalated')->messages_sent->toBe(0)
        ->and(inWs($this->ws, fn () => Call::query()->sole()->reason))->toBe('no_number')
        ->and(failCalls($this->ws))->toBe(1)
        ->and(inWs($this->ws, fn () => DB::table('orders_events')->where('type', 'confirmation_failed')->count()))->toBe(1)
        // Trik HQ's timeline still counts it as a confirmation that failed
        ->and(inWs($this->ws, fn () => DB::selectOne("select detail->>'outcome' as outcome from admin_workspace_timeline(?) where kind = 'confirmation.failed'", [$this->ws]))?->outcome)->toBe('no_number');
});

it('tells a person when the number goes away between the first message and the reminder', function (): void {
    $run = failOrder($this->ws);
    failSent($this->ws, $run, 'wamid.F7');
    failNumber($this->ws, 'disconnected');
    $this->travel(61)->minutes();
    failTick($this->ws, $run);
    $this->travel(61)->minutes();
    failTick($this->ws, $run);

    expect(failOrderRow($this->ws, $run))->needs_call_at->not->toBeNull()->stage->toBe('needs_call')->and(failCalls($this->ws))->toBe(1);
});

it('sends the first message when the team asks for it after the number is back', function (): void {
    failNumber($this->ws, 'disconnected');
    $run = failOrder($this->ws);
    $this->travel(4)->hours();
    failTick($this->ws, $run);
    $remind = fn () => inboxAs([...$this->s['owner']['headers'], 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/confirmation/bulk', ['action' => 'remind', 'order_ids' => [$run->order_id]])->assertOk()->json('data.0.result');
    expect($remind())->toBe('skipped')->and(failOrderRow($this->ws, $run)->needs_call_reason)->toBe('no_number'); // still no number: nothing changes

    failNumber($this->ws, 'active');
    expect($remind())->toBe('sent')
        ->and(failOrderRow($this->ws, $run))->status->value->toBe('confirming')->needs_call_at->toBeNull()
        ->and(inWs($this->ws, fn () => $run->refresh()))->messages_sent->toBe(1)->reminders_sent->toBe(0);
});

it("keeps a first message the number was missing for out of the seller's quiet hours", function (): void {
    config(['trik.features.confirmation_ladder' => 'all']);
    failNumber($this->ws, 'disconnected');
    $run = failOrder($this->ws);
    failNumber($this->ws, 'active');
    $this->travel(31)->minutes();
    $local = now()->setTimezone(app(WorkspaceLocale::class)->timezone($this->ws));
    $range = $local->copy()->subHour()->format('H:i').'-'.$local->copy()->addHours(2)->format('H:i');
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['ladder' => ['quiet_hours' => $range]])->assertOk();

    expect(failTick($this->ws, $run))->messages_sent->toBe(0)->next_action_at->gt(now()->addHour())->toBeTrue();
    $this->travel(3)->hours();
    expect(failTick($this->ws, $run)->messages_sent)->toBe(1);
});

it("moves the System Lab's clock past a message that is still queued", function (): void {
    $run = failOrder($this->ws);
    failSent($this->ws, $run, 'wamid.F9');
    app(TenantContext::class)->run($this->ws, fn () => Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]));
    app()->forgetInstance(SandboxWorkspaces::class); // it remembers "not a sandbox"
    $state = inWs($this->ws, function () use ($run): ?array {
        app(LabSetup::class)->fastForward($run->order_id); // the reminder, queued a moment ago

        return app(LabSetup::class)->fastForward($run->order_id);
    });
    expect($state)->toMatchArray(['status' => 'escalated', 'outcome' => 'no_reply', 'reminders_sent' => 1]);
});
