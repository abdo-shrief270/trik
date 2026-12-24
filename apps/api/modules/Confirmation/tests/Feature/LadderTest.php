<?php

declare(strict_types=1);

use App\Support\Messaging\SmsSender;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Confirmation\Infrastructure\Models\Attempt;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\WorkspaceLocale;

/*
 * The confirmation ladder (#194): template, reminders, then the call queue; every step logged with its estimated cost;
 * a customer's own words stop it; a failed send skips to a person; no reminder in the seller's quiet hours. With the
 * not-on-WhatsApp check (#198) and its SMS fallback (a fake sender: no provider yet).
 */
beforeEach(function (): void {
    config(['trik.features.confirmation_ladder' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.order_checks' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Ladder Store');
    $this->ws = $this->s['ws'];
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('L-1')));
    $this->run = inWs($this->ws, fn () => ConfirmationRun::query()->sole());
});

function runOf(string $ws, string $id): ConfirmationRun
{
    return inWs($ws, fn (): ConfirmationRun => ConfirmationRun::query()->findOrFail($id));
}

it('logs each step of the ladder with its estimated cost', function (): void {
    $attempts = inboxAs($this->s['owner']['headers'])->getJson("/v1/orders/{$this->order->id}/attempts")->assertOk();
    expect($attempts->json('data.0'))->toMatchArray(['channel' => 'whatsapp', 'step' => 'first'])
        ->and($attempts->json('data.0.cost_micros'))->toBeGreaterThan(0)
        ->and($attempts->json('meta.cost_micros'))->toBe($attempts->json('data.0.cost_micros'))
        ->and($attempts->json('meta.cost_egp.amount_minor'))->toBeGreaterThan(0)
        ->and($attempts->json('meta.cost_egp.currency'))->toBe('EGP');

    inWs($this->ws, fn () => Message::query()->update(['status' => 'sent', 'sent_at' => now()])); // it reached WhatsApp
    $engine = app(ConfirmationEngine::class);
    $this->travel(61)->minutes();
    inWs($this->ws, fn () => $engine->advance($this->run->id)); // the reminder
    $this->travel(61)->minutes();
    inWs($this->ws, fn () => $engine->advance($this->run->id)); // then a person

    $steps = inWs($this->ws, fn () => Attempt::query()->where('order_id', $this->order->id)->orderBy('created_at')->orderBy('id')->get(['channel', 'step', 'outcome'])->toArray());
    expect(array_map(fn ($a) => $a['channel'].':'.$a['step'], $steps))->toBe(['whatsapp:first', 'whatsapp:reminder', 'call:queued'])
        ->and(inWs($this->ws, fn () => Call::query()->sole()->reason))->toBe('no_reply');
    // another workspace reads nothing
    inboxAs(ownerWithWorkspace('Other')['headers'])->getJson("/v1/orders/{$this->order->id}/attempts")->assertNotFound();
});

it('stops reminding when the customer writes instead of tapping, and hands the order to a person', function (): void {
    deliver($this->s['number'], customerWrites(text: 'هو الأوردر هيوصل امتى؟', id: 'wamid.T1'));

    expect(runOf($this->ws, $this->run->id))->status->value->toBe('escalated')->outcome->toBe('customer_replied')
        ->and(inWs($this->ws, fn () => Order::query()->find($this->order->id)->needs_call_reason))->toBe('customer_replied')
        ->and(inWs($this->ws, fn () => Call::query()->sole()->reason))->toBe('customer_replied');
    // the run no longer sends anything
    $this->travel(3)->hours();
    $before = inWs($this->ws, fn () => Message::query()->where('direction', 'out')->count());
    inWs($this->ws, fn () => app(ConfirmationEngine::class)->advance($this->run->id));
    expect(inWs($this->ws, fn () => Message::query()->where('direction', 'out')->count()))->toBe($before);
});

it('keeps reminding when the seller turned stop-on-reply off, or the ladder flag is off', function (bool $flag): void {
    if ($flag) {
        inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['ladder' => ['stop_on_reply' => false]])->assertOk();
    } else {
        config(['trik.features.confirmation_ladder' => 'none']);
    }
    deliver($this->s['number'], customerWrites(text: 'تمام', id: 'wamid.T2'));
    expect(runOf($this->ws, $this->run->id)->status->value)->toBe('sent');
})->with([true, false]);

it("skips to a person when the customer's number is not on WhatsApp, flags it, and sends the fake SMS", function (): void {
    $sms = new class implements SmsSender
    {
        public array $sent = [];

        public function send(string $phoneDigits, string $text): string
        {
            $this->sent[] = [$phoneDigits, $text];

            return 'sms-1';
        }

        public function name(): string
        {
            return 'test';
        }

        public function usable(): bool
        {
            return true;
        }
    };
    app()->instance(SmsSender::class, $sms);
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['checks' => ['enabled' => true, 'sms_fallback' => true]])->assertOk();
    $message = inWs($this->ws, fn () => Message::query()->sole());
    inWs($this->ws, fn () => Message::query()->whereKey($message->id)->update(['provider_message_id' => 'wamid.OUT1', 'status' => 'sent']));

    deliver($this->s['number'], CloudApi::status('wamid.OUT1', 'failed'));

    expect(runOf($this->ws, $this->run->id))->status->value->toBe('escalated')->outcome->toBe('not_on_whatsapp');
    $order = inWs($this->ws, fn () => Order::query()->find($this->order->id));
    expect($order->checks)->toContain('not_on_whatsapp')
        ->and($sms->sent)->toHaveCount(1)
        ->and($sms->sent[0][0])->toBe('201012345678')
        ->and($sms->sent[0][1])->toContain('#L-1')
        ->and(inWs($this->ws, fn () => Attempt::query()->where('channel', 'sms')->sole()->outcome))->toBe('sent');
    expect(inboxAs($this->s['owner']['headers'])->getJson("/v1/orders/{$this->order->id}")->json('data.checks'))->toContain('not_on_whatsapp');
});

it('holds reminders back during the quiet hours, then sends them', function (): void {
    $tz = app(WorkspaceLocale::class)->timezone($this->ws);
    $this->travel(61)->minutes();
    $local = now()->setTimezone($tz);
    $range = $local->copy()->subHour()->format('H:i').'-'.$local->copy()->addHours(2)->format('H:i');
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['ladder' => ['quiet_hours' => $range]])->assertOk();

    inWs($this->ws, fn () => app(ConfirmationEngine::class)->advance($this->run->id));
    $run = runOf($this->ws, $this->run->id);
    expect($run->reminders_sent)->toBe(0)
        ->and($run->next_action_at->gt(now()->addHour()))->toBeTrue();

    $this->travel(3)->hours();
    inWs($this->ws, fn () => app(ConfirmationEngine::class)->advance($this->run->id));
    expect(runOf($this->ws, $this->run->id)->reminders_sent)->toBe(1);
});
