<?php

declare(strict_types=1);

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\Turns;
use App\Support\Queue\WaitsItsTurn;
use App\Support\Queue\WorkerSession;
use App\Support\Realtime\Realtime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Orders\Application\RecordOrder;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DeliveryKind;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\NumberLock;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * A customer who sends 1, 2, 3, 4 is never shown or answered in another order, and replies to one customer leave in the
 * order they were written (the module README, "Message order").
 */

/** What the customer wrote, oldest first, as the inbox shows it. */
function threadOf(array $inbox, int $perPage = 50): array
{
    $texts = [];
    $cursor = null;
    do {
        $page = inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations/'.$inbox['conversation'].'/messages?per_page='.$perPage.($cursor === null ? '' : '&cursor='.$cursor))->assertOk();
        array_push($texts, ...array_map(fn (array $m): string => (string) ($m['content']['text']['body'] ?? $m['content']['text'] ?? ''), $page->json('data')));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    return array_reverse($texts);
}

/** A customer's text written at $at (WhatsApp's clock), or a tap on a button. */
function writtenAt(string $pnid, int $at, string $text, string $from = '201012345678', ?string $button = null): array
{
    return CloudApi::wrap($pnid, ['messages' => [['from' => $from, 'id' => 'wamid.'.str()->random(12), 'timestamp' => (string) $at,
        ...($button === null ? ['type' => 'text', 'text' => ['body' => $text]] : ['type' => 'button', 'button' => ['text' => $text, 'payload' => $button]])]]]);
}

function storeUnprocessed(WhatsAppNumber $number, array $payload): WebhookEvent
{
    return WebhookEvent::query()->create(['number_id' => $number->id, 'provider' => Provider::Fake, 'payload' => $payload, 'only_statuses' => DeliveryKind::statusesOnly($payload)]);
}

/** What a message sets off: writes the message down. */
final class SetOff implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    /** @var list<string> */
    public static array $ran = [];

    public function __construct(public string $phone, public string $messageId, public string $text) {}

    public function turn(): ?Turn
    {
        return Turn::customer($this->phone, $this->messageId);
    }

    public function handle(): void
    {
        self::$ran[] = $this->text;
    }
}

describe('the drain', function (): void {
    it('leaves a number another worker is draining alone, never its statuses or another number, and is not needed again', function (): void {
        $inbox = inboxWithConversation();
        $ws = $inbox['workspace'];
        inWs($ws, function () use ($inbox, $ws): void {
            $other = app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-other', ['api_key' => 'k']);
            $two = storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, time(), '2'));
            $status = storeUnprocessed($inbox['number'], CloudApi::status('wamid.X', 'read', $inbox['number']->external_id));
            $theirs = storeUnprocessed($other, writtenAt('PNID-other', time(), 'x', '201099999999'));

            $lock = Cache::lock(NumberLock::name($inbox['number']->id), 60);
            expect($lock->get())->toBeTrue();
            ProcessWebhookEvents::dispatchSync($ws);
            expect($two->fresh()->processed_at)->toBeNull()
                ->and($status->fresh()->processed_at)->not->toBeNull()
                ->and($theirs->fresh()->processed_at)->not->toBeNull();

            $lock->release();
            ProcessWebhookEvents::dispatchSync($ws);
            expect($two->fresh()->processed_at)->not->toBeNull();
        });
    });

    it('picks up a delivery that is stored while a batch is finishing, although its own job was turned away', function (): void {
        $inbox = inboxWithConversation();
        inWs($inbox['workspace'], function () use ($inbox): void {
            $late = null;
            Event::listen(MessagesLogged::class, function () use ($inbox, &$late): void {
                if ($late === null) {
                    $late = false;
                    DB::afterCommit(function () use ($inbox, &$late): void {
                        // stored after the holder read its batch; its job runs at once, finds the number taken and ends
                        $late = storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, time(), 'second'));
                        ProcessWebhookEvents::dispatchSync($inbox['workspace']);
                        expect($late->fresh()->processed_at)->toBeNull();
                    });
                }
            });
            storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, time(), 'first'));
            ProcessWebhookEvents::dispatchSync($inbox['workspace']);
            expect($late->fresh()->processed_at)->not->toBeNull();
        });
        expect(array_slice(threadOf($inbox), -2))->toBe(['first', 'second']);
    });

    it('sets off the first message\'s work before it takes the second one, also when a delivery of the batch fails', function (): void {
        $inbox = inboxWithConversation();
        $seen = [];
        Event::listen(MessagesLogged::class, function (MessagesLogged $e) use (&$seen): void {
            $text = $e->messages[0]->preview;
            throw_if(in_array('bad', array_map(fn ($m) => $m->preview, $e->messages), true), RuntimeException::class, 'not this one');
            DB::afterCommit(function () use (&$seen, $text): void {
                $seen[] = "stored {$text}";
            });
        });
        Event::listen(MessageReceived::class, function (MessageReceived $e) use (&$seen): void {
            $seen[] = "told {$e->message->text}";
        });
        inWs($inbox['workspace'], function () use ($inbox): void {
            foreach (['1', 'bad', '2'] as $text) {
                storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, time(), $text));
            }
            ProcessWebhookEvents::dispatchSync($inbox['workspace']);
            expect(WebhookEvent::query()->whereNull('processed_at')->sole()->attempts)->toBe(1);
        });
        expect($seen)->toBe(['stored 1', 'told 1', 'stored 2', 'told 2']);
    });

    it('keeps a second message\'s work back until the first one\'s is queued too, when one batch holds both', function (): void {
        useRedisQueue();
        SetOff::$ran = [];
        $inbox = inboxWithConversation();
        queueWork();
        // one module queues for the second message as soon as the batch is stored, another for the first one a moment later
        Event::listen(MessagesLogged::class, fn (MessagesLogged $e) => SetOff::dispatch($e->messages[1]->contactPhone, $e->messages[1]->messageId, '2')->afterCommit());
        Event::listen(MessageReceived::class, function (MessageReceived $e): void {
            if ($e->message->text === '1') {
                queueWork(); // another worker is faster than the batch
                expect(Cache::lock(NumberLock::name($e->numberId), 5)->get())->toBeFalse(); // and can't take the next one yet
                SetOff::dispatch($e->message->from, $e->messageId, '1');
            }
        });
        inWs($inbox['workspace'], function () use ($inbox): void {
            foreach (['1', '2'] as $text) {
                storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, time(), $text));
            }
            ProcessWebhookEvents::dispatchSync($inbox['workspace']);
        });
        queueWork();
        expect(SetOff::$ran)->toBe(['1', '2']);
    });

    it('knows deliveries that hold only statuses', function (array $payload, bool $only): void {
        expect(DeliveryKind::statusesOnly($payload))->toBe($only);
    })->with([
        'a status' => [fn () => CloudApi::status('wamid.X', 'read'), true],
        'a message' => [fn () => CloudApi::inboundText(), false],
        'both in one delivery' => [fn () => ['entry' => [['changes' => [...CloudApi::status('wamid.X', 'read')['entry'][0]['changes'], ...CloudApi::inboundText()['entry'][0]['changes']]]]], false],
        'news about the account' => [fn () => ['entry' => [['changes' => [['field' => 'account_update', 'value' => ['event' => 'X']]]]]], false],
        'something else' => [fn () => ['object' => 'x'], false],
        'broken' => [fn () => ['entry' => 'x'], false],
    ]);
});

describe('the thread', function (): void {
    it('shows messages in the order the customer wrote them, whatever the order WhatsApp delivered them in', function (): void {
        $inbox = inboxWithConversation(minutesAgo: 60);
        $pnid = $inbox['number']->external_id;
        $t = time() - 600;
        foreach ([2, 4, 1, 3] as $n) { // four deliveries, each a batch of its own
            deliver($inbox['number'], writtenAt($pnid, $t + $n, (string) $n));
        }
        expect(array_slice(threadOf($inbox), -4))->toBe(['1', '2', '3', '4'])
            ->and(array_slice(threadOf($inbox, 1), -4))->toBe(['1', '2', '3', '4']); // page by page, by cursor

        $c = inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data.0');
        expect($c['last_message']['preview'])->toBe('4')
            ->and($c['unread_count'])->toBe(5)
            ->and(strtotime($c['last_message']['at']))->toBe($t + 4);
    });

    it('puts a message that arrives late where it belongs between pages already read', function (): void {
        $inbox = inboxWithConversation(minutesAgo: 60);
        $pnid = $inbox['number']->external_id;
        $t = time() - 600;
        foreach ([1, 3, 4, 5] as $n) {
            deliver($inbox['number'], writtenAt($pnid, $t + $n, (string) $n));
        }
        $url = '/v1/inbox/conversations/'.$inbox['conversation'].'/messages?per_page=2';
        $first = inboxAs($inbox['headers'])->getJson($url)->assertOk();
        deliver($inbox['number'], writtenAt($pnid, $t + 2, '2'));
        $second = inboxAs($inbox['headers'])->getJson($url.'&cursor='.$first->json('meta.next_cursor'))->assertOk();
        expect(array_column(array_column($second->json('data'), 'content'), 'text'))->toBe(['3', '2']);
    });

    it('tells open screens where a late message belongs, and nothing for one that is simply new', function (): void {
        $sent = new RecordingRealtime;
        app()->instance(Realtime::class, $sent);
        $inbox = inboxWithConversation(minutesAgo: 60);
        $t = time() - 600;
        deliver($inbox['number'], writtenAt($inbox['number']->external_id, $t + 5, 'new'));
        deliver($inbox['number'], writtenAt($inbox['number']->external_id, $t, 'late'));
        $events = array_values(array_filter(array_column($sent->sent, 'data'), fn (array $d): bool => $d['type'] === 'conversation.updated'));
        expect($events)->toHaveCount(3)->and($events[1])->not->toHaveKey('late_message_at')
            ->and(strtotime($events[2]['late_message_at']))->toBe($t);
    });

    it('keeps messages of the same second in the order they arrived', function (): void {
        $inbox = inboxWithConversation(minutesAgo: 60);
        $t = time() - 60;
        foreach (['a', 'b', 'c'] as $text) {
            deliver($inbox['number'], writtenAt($inbox['number']->external_id, $t, $text));
        }
        inWs($inbox['workspace'], function () use ($inbox, $t): void { // and within one batch
            foreach (['d', 'e', 'f'] as $text) {
                storeUnprocessed($inbox['number'], writtenAt($inbox['number']->external_id, $t, $text));
            }
            ProcessWebhookEvents::dispatchSync($inbox['workspace']);
        });
        expect(array_slice(threadOf($inbox), -6))->toBe(['a', 'b', 'c', 'd', 'e', 'f']);
    });

    it('does not believe a time that cannot be right', function (int $at): void {
        $inbox = inboxWithConversation(minutesAgo: 60);
        deliver($inbox['number'], writtenAt($inbox['number']->external_id, $at, 'odd'));
        $stored = inWs($inbox['workspace'], fn () => Message::query()->orderByDesc('id')->first()->created_at->getTimestamp());
        expect(abs($stored - time()))->toBeLessThan(10);
    })->with(['none' => 0, 'years ago' => 1_500_000_000, 'far ahead' => 4_000_000_000]);

    it('keeps replying from the number the customer last wrote to when an older message to another number comes late', function (): void {
        $inbox = inboxWithConversation(minutesAgo: 60);
        $other = inWs($inbox['workspace'], fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-other', ['api_key' => 'k']));
        deliver($inbox['number'], writtenAt($inbox['number']->external_id, time() - 10, 'newer'));
        deliver($other, writtenAt('PNID-other', time() - 100, 'older'));
        expect(inWs($inbox['workspace'], fn () => DB::table('inbox_conversations')->value('number_id')))->toBe($inbox['number']->id);
    });
});

describe('what a message sets off', function (): void {
    beforeEach(function (): void {
        $this->shop = confirmationWorkspace();
        [$this->ws, $this->number] = [$this->shop['ws'], $this->shop['number']];
        $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('9001')));
        $this->orderId = $order->id;
        $this->run = inWs($this->ws, fn () => (string) DB::table('confirmation_runs')->value('id'));
        $this->orderStatus = fn (): string => (string) inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $this->orderId)->value('status'));
    });

    it('answers "confirm" then "cancel" in that order, also when another worker has the second one first', function (): void {
        useRedisQueue();
        inWs($this->ws, function (): void {
            storeUnprocessed($this->number, writtenAt('PNID-1', time() - 5, 'تأكيد', button: ReplyAction::Confirm->payload($this->run)));
            storeUnprocessed($this->number, writtenAt('PNID-1', time() - 3, 'إلغاء', button: ReplyAction::Cancel->payload($this->run)));
            ProcessWebhookEvents::dispatchSync($this->ws);
        });
        $confirm = queueTake(); // worker A has "confirm" and is slow; worker B does everything else
        queueWork();
        expect(($this->orderStatus)())->not->toBe('cancelled');
        queueRun($confirm);
        queueWork();
        expect(($this->orderStatus)())->toBe('confirmed');
    });

    it('does not let a button pressed earlier but delivered later undo the newer answer', function (): void {
        $t = time() - 60;
        deliver($this->number, writtenAt('PNID-1', $t + 5, 'تعديل', button: ReplyAction::Change->payload($this->run)));
        deliver($this->number, writtenAt('PNID-1', $t + 6, 'المنتجات', button: ReplyAction::ChangeItems->payload($this->run)));
        $status = fn (): string => (string) inWs($this->ws, fn () => DB::table('confirmation_runs')->value('status'));
        $before = $status();
        deliver($this->number, writtenAt('PNID-1', $t, 'تأكيد', button: ReplyAction::Confirm->payload($this->run)));
        expect($status())->toBe($before)->and(($this->orderStatus)())->not->toBe('confirmed');

        // pressed after it, it counts: the customer decided after all
        deliver($this->number, writtenAt('PNID-1', $t + 20, 'تأكيد', button: ReplyAction::Confirm->payload($this->run)));
        expect(($this->orderStatus)())->toBe('confirmed');
    });

    it('does not let a time in the far future outrank every later answer', function (): void {
        deliver($this->number, writtenAt('PNID-1', 4_000_000_000, 'تعديل', button: ReplyAction::Change->payload($this->run)));
        expect(($this->orderStatus)())->not->toBe('confirmed');
        $this->travel(5)->seconds();
        deliver($this->number, writtenAt('PNID-1', now()->getTimestamp(), 'تأكيد', button: ReplyAction::Confirm->payload($this->run)));
        expect(($this->orderStatus)())->toBe('confirmed');
    });
});

describe('replies', function (): void {
    beforeEach(function (): void {
        useRedisQueue();
        $owner = ownerWithWorkspace();
        $this->ws = $owner['workspace'];
        $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
        $this->reply = fn (string $text, string $to = '201012345678'): string => inWs($this->ws, fn () => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString($to), new TextMessage($text))->id);
        $this->sent = fn (): array => array_map(fn (array $s): string => $s['message']->body, app(FakeWhatsApp::class)->sent);
        $this->message = fn (string $id): Message => inWs($this->ws, fn () => Message::query()->findOrFail($id));
    });

    it('leave in the order they were written, on two workers', function (): void {
        foreach (['1', '2', '3'] as $text) {
            ($this->reply)($text);
        }
        ($this->reply)('to someone else', '201099999999');
        $first = queueTake(); // one worker is slow with the first
        queueWork();
        expect(($this->sent)())->toBe(['to someone else']);
        queueRun($first);
        queueWork();
        expect(($this->sent)())->toBe(['to someone else', '1', '2', '3']);
    });

    it('wait for the first one\'s retry', function (): void {
        app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('bad gateway', true, 502));
        ($this->reply)('1');
        ($this->reply)('2');
        queueWork();
        expect(($this->sent)())->toBe([]);
        $this->travel(11)->seconds();
        queueWork();
        expect(($this->sent)())->toBe(['1', '2']);
    });

    it('never leave after a later one: one that keeps failing is marked failed after its hold, and the next goes', function (): void {
        foreach (range(1, 6) as $_) {
            app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('bad gateway', true, 502));
        }
        $one = ($this->reply)('1');
        $two = ($this->reply)('2');
        foreach ([0, 11, 31, 61, 121, 301] as $wait) { // its six tries, in under ten minutes
            $this->travel($wait)->seconds();
            queueWork();
        }
        expect(($this->sent)())->toBe([])->and(($this->message)($two)->status->value)->toBe('queued');

        $this->travel(90)->seconds();
        queueWork();
        expect(($this->sent)())->toBe(['2'])
            ->and(($this->message)($one)->status->value)->toBe('failed')
            ->and(($this->message)($one)->error['code'])->toBe('send-overtaken');

        $this->travel(901)->seconds(); // its own next try finds that and sends nothing
        queueWork();
        expect(($this->sent)())->toBe(['2']);
    });

    it('all arrive, in order, when WhatsApp is down for some minutes', function (): void {
        foreach (range(1, 5) as $_) {
            app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('Could not reach meta_cloud', true));
        }
        ($this->reply)('order confirmation');
        ($this->reply)('2');
        foreach ([0, 15, 35, 70, 135, 310] as $wait) { // each call takes its time, too
            $this->travel($wait)->seconds();
            queueWork();
        }
        expect(($this->sent)())->toBe(['order confirmation', '2']);
    });

    it('do not wait for ten minutes when the first one\'s worker was killed', function (): void {
        $one = ($this->reply)('1');
        ($this->reply)('2');
        $killed = queueTake();
        expect(app(Turns::class)->enter($killed, app(Turns::class)->of($killed)))->toBeTrue(); // running, and never heard of again
        queueWork();
        $this->travel(70)->seconds();
        queueWork();
        expect(($this->sent)())->toBe([]);
        $this->travel(8)->seconds();
        queueWork();
        expect(($this->sent)())->toBe(['2'])->and(($this->message)($one)->error['code'])->toBe('send-overtaken');
        queueRun($killed); // it comes back in an hour
        expect(($this->sent)())->toBe(['2']);
    });

    it('are sent about a minute later when a worker was killed with the first one, once and in order', function (bool $sent): void {
        app(WorkerSession::class)->starts(60); // as in queue:work
        $one = ($this->reply)('1');
        ($this->reply)('2');
        $killed = queueTake();
        app(Turns::class)->enter($killed, app(Turns::class)->of($killed));
        expect(Cache::lock('whatsapp-send:'.$one, 120, $killed->uuid())->get())->toBeTrue(); // in the middle of the call
        if ($sent) {
            inWs($this->ws, fn () => Message::query()->whereKey($one)->update(['status' => 'sent', 'provider_message_id' => 'wamid.sent'])); // or right after it
        }
        queueWork();
        $this->travel(60)->seconds();
        queueWork();
        expect(($this->sent)())->toBe([]);
        $this->travel(6)->seconds();
        queueWork();
        expect(($this->sent)())->toBe($sent ? ['2'] : ['1', '2'])->and(($this->message)($one)->status->value)->toBe('sent');
    })->with(['before WhatsApp had it' => false, 'after it was stored as sent' => true]);

    it('all wait out a pause WhatsApp puts on the number, which is not the first one\'s fault', function (): void {
        app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('slow down', true, 429, '130429', retryAfter: 300));
        ($this->reply)('1');
        ($this->reply)('2');
        queueWork();
        $this->travel(200)->seconds();
        queueWork();
        expect(($this->sent)())->toBe([]);
        $this->travel(101)->seconds();
        queueWork();
        expect(($this->sent)())->toBe(['1', '2']);
    });

    it('go on at once when the first one fails for good', function (): void {
        app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('not on WhatsApp', false, 400, '131026'));
        ($this->reply)('1');
        ($this->reply)('2');
        queueWork();
        expect(($this->sent)())->toBe(['2']);
    });

    it('have all their tries when nothing waits behind them', function (): void {
        foreach (range(1, 4) as $_) {
            app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('bad gateway', true, 502));
        }
        ($this->reply)('1');
        foreach ([0, 11, 31, 61, 121] as $wait) {
            $this->travel($wait)->seconds();
            queueWork();
        }
        expect(($this->sent)())->toBe(['1']);
    });
});
