<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\AcceptWebhook;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The order of messages (the module README, "Message order") while the Go services do a part of the work (ADR 0017): both
 * store deliveries of one number, and a campaign of the dispatcher shares the number with a customer's line of replies.
 */

it('keeps a customer\'s messages in order when Go stores some of a second\'s deliveries and Laravel the others', function (): void {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+20 100 000 0000', 'verified_name' => 'Store'])]);
    $ws = ownerWithWorkspace()['workspace'];
    $number = inWs($ws, fn () => app(ConnectNumber::class)->handle(Provider::MetaCloud, 'PNID-1', ['access_token' => 't'], 'other'));
    $told = [];
    Event::listen(MessageReceived::class, function (MessageReceived $e) use (&$told): void {
        $told[] = $e->message->text;
    });

    $second = now()->startOfSecond();
    $payload = fn (string $text): array => CloudApi::wrap('PNID-1', ['messages' => [['from' => '201012345678', 'id' => 'wamid.'.$text, 'timestamp' => (string) $second->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]]]);
    foreach (['1' => 'go', '2' => 'laravel', '3' => 'go', '4' => 'laravel'] as $text => $by) {
        $at = $second->copy()->addMilliseconds(100 * (int) $text);
        $this->travelTo($at);
        inWs($ws, function () use ($by, $payload, $text, $at, $ws, $number): void {
            if ($by === 'laravel') {
                app(AcceptWebhook::class)->handle($number->id, Provider::MetaCloud, $payload((string) $text));

                return;
            }
            DB::statement('set role trik_ingest');
            try {
                DB::selectOne('select whatsapp_ingest_store(array[?]::uuid[], array[?]::uuid[], array[?]::uuid[], array[?]::timestamptz[], array[?]::text[], false)',
                    [(string) Str::uuid7($at), $ws, $number->id, $at->format('Y-m-d H:i:s.uP'), json_encode($payload((string) $text))], false);
            } finally {
                DB::statement('set role trik_app');
            }
        });
    }
    $this->travelBack();
    inWs($ws, fn () => app()->call([new ProcessWebhookEvents($ws), 'handle']));

    expect($told)->toBe(['1', '2', '3', '4'])
        ->and(inWs($ws, fn () => DB::table('whatsapp_messages')->orderBy('created_at')->orderBy('id')->selectRaw("body->>'text' as text")->pluck('text')->all()))->toBe(['1', '2', '3', '4']);
});

describe('replies on a number the dispatcher sends a campaign from', function (): void {
    beforeEach(function (): void {
        useRedisQueue();
        Sleep::fake();
        $this->ws = ownerWithWorkspace()['workspace'];
        $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
        inWs($this->ws, fn () => NumberPace::share($this->number));
        $this->reply = fn (string $text): string => inWs($this->ws, fn () => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201012345678'), new TextMessage($text))->id);
        $this->sent = fn (): array => array_map(fn (array $s): string => $s['message']->body, app(FakeWhatsApp::class)->sent);
        $this->pause = fn (?int $seconds) => inWs($this->ws, fn () => DB::update('update whatsapp_number_pace set cool_until = clock_timestamp() + make_interval(secs => ?)', [$seconds]));
        $this->message = fn (string $id): Message => inWs($this->ws, fn () => Message::query()->findOrFail($id));
    });

    it('wait out one pause after the other, however many, and are never failed for it', function (): void {
        $ids = [($this->reply)('1'), ($this->reply)('2')];
        ($this->pause)(30);
        foreach (range(1, 25) as $_) { // over ten minutes, more pauses than a message has tries
            queueWork();
            $this->travel(31)->seconds();
        }
        foreach ($ids as $id) {
            expect(($this->message)($id))->status->value->toBe('queued')->attempts->toBe(0)->error->toBeNull();
        }
        ($this->pause)(null);
        queueWork();
        expect(($this->sent)())->toBe(['1', '2']);
    });

    it('are tried again when WhatsApp says "slower" to them too, and only "too many to this customer" ends', function (): void {
        $refuse = function (int $times, string $code): void {
            foreach (range(1, $times) as $_) {
                app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('slow down', true, 429, $code));
            }
        };
        $work = function (int $runs): void {
            foreach (range(1, $runs) as $_) {
                queueWork();
                ($this->pause)(null); // by the database's clock, which doesn't travel
                $this->travel(66)->seconds();
            }
        };
        $refuse(12, '130429');
        ($this->reply)('1');
        ($this->reply)('2');
        $work(14);
        expect(($this->sent)())->toBe(['1', '2']);

        $refuse(8, '131056');
        $id = ($this->reply)('3');
        $work(10);
        expect(($this->sent)())->toBe(['1', '2'])->and(($this->message)($id))->status->value->toBe('failed')->attempts->toBe(8);
    });

    it('keep the count of their own failed tries over a pause', function (): void {
        foreach (range(1, 9) as $_) {
            app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('bad gateway', true, 502));
        }
        $id = ($this->reply)('1');
        foreach ([10, 30, 60, 120, 300, 900, 1200, 1] as $backoff) { // well within the two hours a message may take
            foreach ([[null, $backoff], [30, 30]] as [$pause, $wait]) {
                ($this->pause)($pause);
                queueWork();
                $this->travel($wait + 1)->seconds();
            }
        }
        expect(($this->message)($id))->status->value->toBe('failed')->attempts->toBe(8);
    });
});
