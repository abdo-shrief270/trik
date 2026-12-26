<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\CampaignHold;
use Modules\WhatsApp\Application\CancelBroadcast;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\Dialog360Provider;
use Modules\WhatsApp\Infrastructure\Providers\MetaCloudProvider;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * WhatsApp gave no clear answer: the customer may have the message. A campaign gives it up (`send-outcome-unknown`), as the
 * Go dispatcher does; order confirmations and replies are sent again, as ever. Against the real HTTP adapters.
 */
beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->ws = ownerWithWorkspace()['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => WhatsAppNumber::query()->forceCreate(['id' => (string) Str::uuid7(),
        'provider' => Provider::MetaCloud, 'external_id' => 'PNID-7', 'waba_id' => '1', 'credentials' => ['access_token' => 'meta-token'], 'status' => 'active']));
    $this->broadcast = (string) Str::uuid7();
});

function unclearCampaign(int $count): void
{
    Queue::fake([DrainBroadcast::class]);
    inWs(test()->ws, fn (): int => app(SendBroadcast::class)->handle(test()->number, test()->broadcast, new TemplateMessage('summer_sale', 'ar'),
        array_map(fn (int $i): PhoneNumber => PhoneNumber::fromString((string) (201000000000 + $i)), range(1, $count))));
}

function unclearRun(): void
{
    inWs(test()->ws, fn () => (new DrainBroadcast(test()->number->id, test()->broadcast, new TemplateMessage('summer_sale', 'ar')))->handle(app(ProviderRegistry::class)));
}

/** Every wait is over. */
function unclearLater(): void
{
    test()->travel(2)->minutes();
    inWs(test()->ws, fn () => DB::update('update whatsapp_broadcast_sends set lease_until = null where broadcast_id = ?', [test()->broadcast]));
}

/** What WhatsApp was asked, by customer. @return array<string, int> */
function unclearAsked(): array
{
    return array_count_values(Http::recorded()->map(fn (array $pair): string => (string) $pair[0]['to'])->all());
}

/** @return array<string, int> */
function unclearCounts(): array
{
    $c = inWs(test()->ws, fn () => app(BroadcastStats::class)->of(test()->broadcast));

    return array_filter(['queued' => $c->queued, 'sent' => $c->sent, 'delivered' => $c->delivered, 'failed' => $c->failed]);
}

/** @return array<string, mixed> */
function unclearError(string $phone): array
{
    return json_decode((string) inWs(test()->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('contact_phone', $phone)->value('error')), true) ?? [];
}

function unclearTaken(): mixed
{
    return Http::response(['messages' => [['id' => 'wamid.'.Str::random(12)]]]);
}

it('does with each answer what the Go dispatcher does', function (array $answer): void {
    unclearCampaign(1);
    Http::fake(['graph.facebook.com/*/messages' => Http::sequence()->push($answer['body'], $answer['status'])->whenEmpty(unclearTaken())]);
    unclearRun();
    unclearLater();
    unclearRun();

    expect([count(Http::recorded()), unclearCounts()])->toBe(match ($answer['then']) {
        'sent' => [1, ['sent' => 1]],
        'failed', 'unknown' => [1, ['failed' => 1]],
        'again' => [2, ['sent' => 1]],
    });
    if ($answer['status'] >= 300 && $answer['then'] !== 'again') {
        expect(unclearError('201000000001') == DrainBroadcast::IN_DOUBT)->toBe($answer['then'] === 'unknown');
    }
})->with(fn (): array => array_column(array_map(fn (array $a): array => [$a['name'], [$a]],
    json_decode((string) file_get_contents(__DIR__.'/../../../../../../packages/contracts/fixtures/whatsapp-send-answers.json'), true, flags: JSON_THROW_ON_ERROR)['answers']), 1, 0));

it('reads the same answers the same way from 360dialog, and from a gateway that quotes the token', function (): void {
    $answers = json_decode((string) file_get_contents(__DIR__.'/../../../../../../packages/contracts/fixtures/whatsapp-send-answers.json'), true, flags: JSON_THROW_ON_ERROR)['answers'];
    $answers[] = ['name' => 'a page with the token in it', 'status' => 502, 'body' => '<html>Bearer meta-token: upstream failed</html>', 'then' => 'unknown'];
    $read = function (Provider $provider, array $answer): string {
        $http = (new Factory)->preventStrayRequests()->fake(['*' => Factory::response($answer['body'], $answer['status'])]);
        $number = new ConnectedNumber('n', $provider, 'PNID-7', '1', ['access_token' => 'meta-token', 'api_key' => 'd360-key']);
        try {
            ($provider === Provider::MetaCloud ? new MetaCloudProvider($number, $http) : new Dialog360Provider($number, $http))->send(PhoneNumber::fromString('201000000001'), new TextMessage('hi'));
        } catch (ProviderRequestFailed $e) {
            expect($e->getMessage())->not->toContain('meta-token');

            return $e->mayHaveArrived ? 'unknown' : ($e->retryable ? 'again' : 'failed');
        }

        return 'sent';
    };

    foreach ($answers as $answer) {
        expect($read(Provider::MetaCloud, $answer))->toBe($answer['then'], $answer['name']);
        if (! str_contains($answer['body'], 'meta-token')) {
            expect($read(Provider::Dialog360, $answer))->toBe($answer['then'], $answer['name']);
        }
    }
});

it('never sends again what left without an answer, and does send what never left', function (string $error, bool $left): void {
    unclearCampaign(2);
    $asked = [];
    Http::fake(['graph.facebook.com/*/messages' => function ($request) use ($error, &$asked) {
        $to = (string) $request['to'];
        $asked[$to] = ($asked[$to] ?? 0) + 1;
        if ($to === '201000000001' && $asked[$to] === 1) {
            $psr = new Request('POST', 'https://graph.facebook.com');
            throw new ConnectionException('lost', 0, $error === 'never connected' ? new ConnectException('lost', $psr) : new NetworkTimeoutException('lost', $psr));
        }

        return unclearTaken();
    }]);
    unclearRun();
    unclearLater();
    unclearRun();

    expect($asked)->toEqual(['201000000001' => $left ? 1 : 2, '201000000002' => 1])
        ->and(unclearCounts())->toBe($left ? ['sent' => 1, 'failed' => 1] : ['sent' => 2]);
})->with(['a timeout after it left' => ['no answer', true], 'the connection was refused' => ['never connected', false]]);

it('tells the two apart on a real connection', function (): void {
    // takes one request and hangs up; then nobody listens there any more
    $server = Process::start([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 20); fread($c, 8192); fclose($c); fclose($s); echo "closed\n";']);
    for ($i = 0; $i < 200 && ! str_contains($server->output(), "\n"); $i++) {
        usleep(20_000);
    }
    config(['whatsapp.providers.meta_cloud.graph_url' => 'http://'.trim($server->output())]);
    Http::allowStrayRequests();
    $ask = function (): ProviderRequestFailed {
        try {
            app(ProviderRegistry::class)->for($this->number->toConnected())->send(PhoneNumber::fromString('201000000001'), new TextMessage('hi'));
        } catch (ProviderRequestFailed $e) {
            return $e;
        }
        throw new LogicException('It was sent.');
    };

    $first = inWs($this->ws, $ask);
    $server->wait();
    $second = inWs($this->ws, $ask);
    expect([$first->mayHaveArrived, $first->retryable])->toBe([true, true])->and([$second->mayHaveArrived, $second->retryable])->toBe([false, true]);
});

it('holds the campaign after eight failures in a row, so an outage does not use up its customers', function (): void {
    $this->freezeSecond(); // the hold ends on a whole second: a real one passing between two lines is not what this is about
    unclearCampaign(40);
    $down = true;
    Http::fake(['graph.facebook.com/*/messages' => function () use (&$down) {
        return $down ? Http::response('<html>502 Bad Gateway</html>', 502) : unclearTaken();
    }]);

    unclearRun();
    expect(unclearCounts())->toBe(['queued' => 32, 'failed' => 8])->and(CampaignHold::secondsFor($this->number->id))->toBe(2);
    unclearRun(); // still held: nothing is asked
    expect(Http::recorded())->toHaveCount(8);

    $this->travel(3)->seconds();
    unclearRun(); // one probe, and twice as long
    expect(Http::recorded())->toHaveCount(9)->and(CampaignHold::secondsFor($this->number->id))->toBe(4);

    $down = false;
    $this->travel(5)->seconds();
    unclearRun();
    expect(unclearCounts())->toBe(['sent' => 31, 'failed' => 9])->and(max(unclearAsked()))->toBe(1);
});

it('holds all campaigns of the number and no other\'s, for all workers at once, and a cancel ends one meanwhile', function (): void {
    $this->freezeSecond();
    unclearCampaign(12);
    $first = $this->broadcast;
    Http::fake(['graph.facebook.com/*/messages' => Http::response('', 504)]);
    unclearRun();
    $this->broadcast = (string) Str::uuid7();
    unclearCampaign(5);
    unclearRun();
    expect(Http::recorded())->toHaveCount(8)->and(unclearCounts())->toBe(['queued' => 5]);

    // seven more workers whose calls were on their way when the hold began don't make it longer
    foreach (range(1, 7) as $_) {
        CampaignHold::failed($this->number->id);
    }
    expect(CampaignHold::secondsFor($this->number->id))->toBe(2)->and(CampaignHold::secondsFor((string) Str::uuid7()))->toBe(0);

    inWs($this->ws, fn () => app(CancelBroadcast::class)->handle($first));
    $this->travel(3)->seconds();
    $this->broadcast = $first;
    unclearRun();
    expect(Http::recorded())->toHaveCount(8)->and(unclearCounts())->toBe(['failed' => 8]);

    // however long it lasts, a minute at most, and it ends by itself
    foreach (range(1, 10) as $_) {
        $this->travel(61)->seconds();
        CampaignHold::failed($this->number->id);
        expect(CampaignHold::secondsFor($this->number->id))->toBeLessThanOrEqual(60);
    }
    $this->travel(61)->seconds();
    expect(CampaignHold::secondsFor($this->number->id))->toBe(0);
});

it('sends an order confirmation or a reply again after the same answers, as ever', function (Closure $first): void {
    $queue = useRedisQueue();
    $asked = 0;
    Http::fake(['graph.facebook.com/*/messages' => function () use ($first, &$asked) {
        return $asked++ === 0 ? $first() : unclearTaken();
    }]);
    $id = inWs($this->ws, fn (): string => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201000000001'), new TextMessage('Your order is confirmed'))->id);
    $worker = app('queue.worker')->setName('default');
    $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));
    $status = fn (): string => inWs($this->ws, fn (): string => Message::query()->findOrFail($id)->status->value);
    expect($status())->toBe('queued');

    $this->travel(2)->minutes();
    $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));
    expect($status())->toBe('sent')->and($asked)->toBe(2);
})->with([
    'a gateway\'s 502' => [fn () => Http::response('<html>502 Bad Gateway</html>', 502)],
    'no answer' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received')],
]);

it('leaves the send as it is when a receipt comes for it: without an answer Trik never learned WhatsApp\'s id', function (): void {
    unclearCampaign(1);
    Http::fake(['graph.facebook.com/*/messages' => Http::response('', 504)]);
    unclearRun();
    $receipt = CloudApi::wrap('PNID-7', ['statuses' => [['id' => 'wamid.never-seen', 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '201000000001']]]);
    inWs($this->ws, function () use ($receipt): void {
        WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::MetaCloud, 'payload' => $receipt, 'only_statuses' => true]);
        ProcessWebhookEvents::dispatchSync($this->ws);
    });

    expect(unclearCounts())->toBe(['failed' => 1])->and(unclearError('201000000001')['code'])->toBe('send-outcome-unknown');
});
