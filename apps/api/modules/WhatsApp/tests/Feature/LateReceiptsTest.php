<?php

declare(strict_types=1);

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendTag;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * WhatsApp took a message, and its answer never came: Trik doesn't know its id. Its statuses name Trik's own row (SendTag), so they find it.
 */
beforeEach(function (): void {
    $this->ws = ownerWithWorkspace()['workspace'];
    $this->connect = fn (string $ws, Provider $provider = Provider::MetaCloud): WhatsAppNumber => inWs($ws, fn (): WhatsAppNumber => WhatsAppNumber::query()->forceCreate([
        'id' => (string) Str::uuid7(), 'provider' => $provider, 'external_id' => (string) random_int(10 ** 12, 10 ** 13), 'waba_id' => '1',
        'credentials' => $provider === Provider::MetaCloud ? ['access_token' => 'EAA-test-token'] : ['api_key' => 'k'], 'status' => 'active',
    ]));
    $this->number = ($this->connect)($this->ws);
    /** What Meta got: a tag (or null) for each message. */
    $this->got = [];
    $this->answers = false;
    Http::preventStrayRequests();
    Http::fake(function (Request $r) {
        $this->got[] = $r->data()['biz_opaque_callback_data'] ?? null;
        if ($this->answers) {
            return Http::response(['messages' => [['id' => 'wamid.'.count($this->got)]]]);
        }
        $why = 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received';

        throw new ConnectionException($why, 0, new RequestException($why, new PsrRequest('POST', 'https://graph.test')));
    });
    /** Meta reports, with the tag it got. */
    $this->reports = fn (string $wamid, ?string $tag, string $status, ?string $ws = null, ?string $number = null) => inWs($ws ?? $this->ws, function () use ($wamid, $tag, $status, $ws, $number): void {
        $payload = CloudApi::status($wamid, $status, timestamp: now()->getTimestamp());
        if ($tag !== null) {
            data_set($payload, 'entry.0.changes.0.value.statuses.0.biz_opaque_callback_data', $tag);
        }
        WebhookEvent::query()->create(['number_id' => $number ?? $this->number->id, 'provider' => Provider::MetaCloud, 'only_statuses' => true, 'payload' => $payload]);
        ProcessWebhookEvents::dispatchSync($ws ?? $this->ws);
    });
    $this->kept = fn (): int => (int) inWs($this->ws, fn () => DB::table('whatsapp_early_statuses')->count());
    $this->campaign = (string) Str::uuid7();
    $this->sends = function (): void {
        Queue::fake([DrainBroadcast::class]);
        $template = new TemplateMessage('summer_sale', 'ar');
        inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number->id, $this->campaign, $template, [PhoneNumber::fromString('201000000001')]));
        inWs($this->ws, fn () => (new DrainBroadcast($this->number->id, $this->campaign, $template))->withFakeQueueInteractions()->handle(app(ProviderRegistry::class)));
    };
    $this->send = fn (): object => inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->campaign)->first());
    $this->counts = fn (): array => array_filter(inWs($this->ws, fn (): array => (array) DB::table('whatsapp_broadcast_stats')->where('broadcast_id', $this->campaign)->first(LR_COUNTERS)));
});

const LR_COUNTERS = ['queued', 'sent', 'delivered', 'read', 'failed', 'cancelled'];

it('turns a campaign send that was given up into delivered, then read, and counts it once', function (): void {
    ($this->sends)();
    $send = ($this->send)();
    expect($send->status)->toBe('failed')->and(json_decode((string) $send->error, true)['code'])->toBe('send-outcome-unknown')
        ->and($this->got)->toBe([SendTag::of($send->id)])->and(($this->counts)())->toBe(['failed' => 1]);

    ($this->reports)('wamid.LATE', $this->got[0], 'sent');
    ($this->reports)('wamid.LATE', $this->got[0], 'delivered');
    ApplyEarlyStatuses::dispatchSync($this->ws);
    $send = ($this->send)();
    expect($send)->status->toBe('delivered')->provider_message_id->toBe('wamid.LATE')->error->toBeNull()->failed_at->toBeNull()
        ->and($send->sent_at)->not->toBeNull()->and(($this->counts)())->toBe(['delivered' => 1])->and(($this->kept)())->toBe(0);

    ($this->reports)('wamid.LATE', $this->got[0], 'read'); // finds it by the id now
    expect(($this->send)()->status)->toBe('read')->and(($this->counts)())->toBe(['read' => 1])
        ->and((int) inWs($this->ws, fn () => DB::table('message_costs_daily')->sum(DB::raw('billable + free'))))->toBe(1)
        ->and($this->got)->toHaveCount(1);
});

it('says why when WhatsApp reports that it failed', function (): void {
    ($this->sends)();
    ($this->reports)('wamid.LATE', $this->got[0], 'failed');
    ApplyEarlyStatuses::dispatchSync($this->ws);
    expect(($this->send)())->status->toBe('failed')->provider_message_id->toBe('wamid.LATE')->and(($this->counts)())->toBe(['failed' => 1]);
});

it('never sends a single message again that WhatsApp reported on meanwhile', function (): void {
    useRedisQueue();
    $id = inWs($this->ws, fn (): string => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201012345678'), new TextMessage('hi'))->id);
    queueWork(1);
    expect($this->got)->toBe([SendTag::of($id)])->and(inWs($this->ws, fn () => Message::query()->findOrFail($id)->status->value))->toBe('queued');

    ($this->reports)('wamid.FIRST', $this->got[0], 'delivered');
    $this->answers = true;
    $this->travel(11)->seconds(); // its next try
    queueWork();
    $message = inWs($this->ws, fn () => Message::query()->findOrFail($id));
    expect($this->got)->toHaveCount(1)->and($message->provider_message_id)->toBe('wamid.FIRST')->and($message->status->value)->toBe('delivered');
});

it('keeps the report for a message whose next try comes much later', function (string $why): void {
    useRedisQueue();
    $id = inWs($this->ws, fn (): string => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201012345678'), new TextMessage('hi'))->id);
    queueWork(1);
    ($this->reports)('wamid.FIRST', $this->got[0], 'delivered');
    ($this->reports)('wamid.NOBODY', SendTag::of((string) Str::uuid7()), 'delivered');
    if ($why === 'a paused number') { // the queue's own waits reach 20 minutes, too
        inWs($this->ws, fn () => SendRate::throttled($this->number->id, new ProviderRequestFailed('slow down', true, 429, retryAfter: 720)));
    }
    $this->travel(11)->minutes();
    inWs($this->ws, fn () => DB::table('whatsapp_early_statuses')->update(['created_at' => DB::raw("now() - interval '11 minutes'")]));
    ApplyEarlyStatuses::dispatchSync($this->ws, true); // the sweep's
    expect(($this->kept)())->toBe(1);
    $this->answers = true;
    queueWork();
    $this->travel(12)->minutes();
    queueWork();
    expect($this->got)->toHaveCount(1)->and(inWs($this->ws, fn () => Message::query()->findOrFail($id)->provider_message_id))->toBe('wamid.FIRST')->and(($this->kept)())->toBe(0);
})->with(['the workers were away', 'a paused number']);

it('still tries again when WhatsApp said nothing, and keeps one that waits for its answer as it is', function (): void {
    useRedisQueue();
    $id = inWs($this->ws, fn (): string => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201012345678'), new TextMessage('hi'))->id);
    queueWork(1);
    $this->answers = true;
    $this->travel(11)->seconds();
    queueWork();
    expect($this->got)->toHaveCount(2)->and(inWs($this->ws, fn () => Message::query()->findOrFail($id)->provider_message_id))->toBe('wamid.2');

    // the first copy arrived after all: the message has its id, and that report is nobody's
    ($this->reports)('wamid.FIRST', $this->got[0], 'read');
    ApplyEarlyStatuses::dispatchSync($this->ws, true);
    expect(inWs($this->ws, fn () => Message::query()->findOrFail($id)))->provider_message_id->toBe('wamid.2')->and(($this->kept)())->toBe(1);
    $this->travel(11)->minutes();
    inWs($this->ws, fn () => DB::table('whatsapp_early_statuses')->update(['created_at' => DB::raw("now() - interval '11 minutes'")]));
    ApplyEarlyStatuses::dispatchSync($this->ws, true);
    expect(($this->kept)())->toBe(0);
});

it('believes a tag only in its own workspace and from its own number', function (): void {
    ($this->sends)();
    $other = ownerWithWorkspace('Another shop')['workspace'];
    $theirs = ($this->connect)($other);
    ($this->reports)('wamid.X', $this->got[0], 'delivered', $other, $theirs->id);
    ApplyEarlyStatuses::dispatchSync($other, true);
    ($this->reports)('wamid.Y', $this->got[0], 'delivered', number: ($this->connect)($this->ws)->id);
    ($this->reports)('wamid.Z', 'somebody else\'s', 'delivered');
    ApplyEarlyStatuses::dispatchSync($this->ws, true);
    expect(($this->send)())->status->toBe('failed')->provider_message_id->toBeNull();
});

it('is given to Meta alone: 360dialog doesn\'t document it', function (): void {
    $this->answers = true;
    $number = ($this->connect)($this->ws, Provider::Dialog360);
    inWs($this->ws, fn () => app(SendMessage::class)->handle($number, PhoneNumber::fromString('201012345678'), new TextMessage('hi')));
    expect($this->got)->toBe([null]);
});
