<?php

declare(strict_types=1);

use App\Support\Queue\StoredJobs;
use App\Support\Queue\TurnLapsing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Channels\Application\Jobs\SendChannelMessage;
use Modules\Channels\Infrastructure\Models\ChannelMessage;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/* Replies on Messenger and Instagram: each sent once, in the order they were written, also when a process died in between. */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake']);
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    wp26Account($this->ws, 'messenger', '1001');
    foreach (['7001', '7002'] as $person) {
        wp26Deliver(wp26Message('1001', $person, 'hello', 'm_'.Str::random(8)))->assertOk();
    }
    $this->conversations = inWs($this->ws, fn () => DB::table('inbox_conversations')->join('channels_identities as i', 'i.id', '=', 'inbox_conversations.identity_id')
        ->pluck('inbox_conversations.id', 'i.external_id')->all());
    useRedisQueue();
    $this->reply = fn (string $text, string $to = '7001'): string => (string) inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/inbox/conversations/{$this->conversations[$to]}/messages", ['type' => 'text', 'text' => $text])->assertSuccessful()->json('data.id');
    $this->status = fn (string $text): array => inWs($this->ws, fn () => ChannelMessage::query()->whereRaw("body->>'text' = ?", [$text])->firstOrFail()->only('status', 'error'));
    // the scoped fake doesn't outlive a job: what was sent, by the time Meta took it
    $this->sent = fn (): array => inWs($this->ws, fn () => DB::table('channels_messages')->where('direction', 'out')->where('status', 'sent')->orderBy('sent_at')->orderBy('id')->pluck(DB::raw("body->>'text' as text"))->all());
    $this->dies = function (string $text): void { // stored, and the queue never hears of it
        $id = ($this->reply)($text);
        $payload = (string) queueTake()->getRawBody();
        inWs($this->ws, fn () => DB::table('queue_stored_jobs')->insert(['workspace_id' => $this->ws, 'id' => (string) Str::uuid7(), 'line' => json_decode($payload, true)['turn']['lane'],
            'jobs' => json_encode([['queue' => config('queue.connections.redis.queue'), 'payload' => $payload, 'at' => 0]]), 'created_at' => DB::raw("now() - interval '11 seconds'")]));
        expect($id)->not->toBe('');
    };
});

it('sends two replies to one person in order, on two workers, and keeps nobody else waiting', function (): void {
    ($this->reply)('1');
    ($this->reply)('2');
    ($this->reply)('else', '7002');
    $slow = queueTake();
    queueWork();
    expect(($this->sent)())->toBe(['else']);
    queueRun($slow);
    queueWork();
    expect(($this->sent)())->toHaveCount(3)->and(array_values(array_diff(($this->sent)(), ['else'])))->toBe(['1', '2']);
});

it('sends what a killed process left, before the next reply or by itself, and once', function (): void {
    ($this->dies)('1');
    ($this->reply)('2');
    expect(queueWork())->toBe(2)->and(($this->sent)())->toBe(['1', '2']);

    ($this->dies)('3');
    expect(inWs($this->ws, fn () => app(StoredJobs::class)->queueLeft()))->toBe(1);
    queueWork();
    expect(($this->sent)())->toBe(['1', '2', '3']);
});

it('sends a reply once when two workers have it at the same moment', function (): void {
    ($this->reply)('1');
    $first = queueTake();
    Queue::connection('redis')->pushRaw((string) json_encode([...json_decode((string) $first->getRawBody(), true), 'attempts' => 0]), config('queue.connections.redis.queue'));
    [$second, $asked] = [false, 0];
    DB::listen(function (QueryExecuted $q) use (&$second, &$asked): void {
        if (str_starts_with($q->sql, 'select * from "channels_identities"')) {
            $asked++; // for Meta's call
        }
        if (! $second && str_starts_with($q->sql, 'select * from "channels_accounts"')) {
            $second = true; // the first one has read the message and not yet marked it
            queueWork(1);
        }
    });
    queueRun($first);
    expect($second)->toBeTrue()->and($asked)->toBe(1)->and(($this->status)('1')['status'])->toBe('sent');
});

it('fails a reply that nobody could send in time', function (): void {
    ($this->reply)('1');
    $this->travel(SendChannelMessage::LATE_SECONDS)->seconds();
    queueWork();
    expect(($this->status)('1')['status'])->toBe('failed')->and(($this->status)('1')['error']['code'])->toBe('send-too-late');
});

it('fails the first one when it keeps the next waiting for too long, and says when it may have arrived', function (): void {
    foreach (['refused before' => null, 'at Meta when its worker died' => 'sending'] as $text => $code) {
        $id = ($this->reply)($text);
        queueTake();
        inWs($this->ws, function () use ($id, $code): void {
            ChannelMessage::query()->whereKey($id)->update(['error' => $code === null ? null : json_encode(['code' => $code])]);
            event(new TurnLapsing('channel-send:somebody', $id));
        });
        expect(($this->status)($text))->toMatchArray(['status' => 'failed'])->and(($this->status)($text)['error']['code'])->toBe($code === null ? 'send-overtaken' : 'send-outcome-unknown');
    }
    $sent = ($this->reply)('sent', '7002');
    queueWork();
    inWs($this->ws, fn () => event(new TurnLapsing('channel-send:somebody', $sent)));
    expect(($this->status)('sent')['status'])->toBe('sent');
});
