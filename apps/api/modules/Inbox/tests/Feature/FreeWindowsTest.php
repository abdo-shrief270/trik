<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Inbox\Application\ConversationReader;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Webhooks\CloudApiPayloadParser;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The end of the free time after an ad (up to 7 days): Trik starts with 72 hours, and Meta's own end, in the status of a message inside it, is
 * written over them. Statuses come late, twice and out of order.
 */
beforeEach(function (): void {
    $this->freezeSecond();
    Queue::fake([SendOutgoingMessage::class]); // webhook draining still runs inline (sync queue)
    $this->owner = ownerWithWorkspace('Free Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    $this->now = now()->getTimestamp();
    // a customer from an ad, and the answer half an hour later
    $this->answer = function (int $minutesAgo = 30, string $key = 'ad-1'): void {
        deliver($this->number, customerWrites(id: 'wamid.'.$key, fromAd: true, minutesAgo: $minutesAgo));
        $id = inWs($this->ws, fn () => DB::table('inbox_conversations')->value('id'));
        inboxAs([...$this->owner['headers'], 'Idempotency-Key' => $key])->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'أهلاً بيكي'])->assertStatus(202);
    };
    $this->until = fn (): ?int => ($at = inWs($this->ws, fn () => DB::table('inbox_conversations')->value('free_until'))) === null ? null : Carbon::parse($at)->getTimestamp();
});

const FREE_DAY = 86_400;

it('takes Meta\'s end instead of the 72 hours, longer or shorter, and the campaign\'s estimate follows', function (int $hours): void {
    ($this->answer)();
    expect(abs(($this->until)() - ($this->now + 3 * FREE_DAY)))->toBeLessThan(5);

    $end = $this->now + $hours * 3600;
    deliver($this->number, CloudApi::freeEntryStatus('wamid.OUT', $this->now, $end));
    expect(($this->until)())->toBe($end);
    $window = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.window');
    expect($window)->toMatchArray(['free_until' => Carbon::createFromTimestamp($end)->format(DATE_ATOM), 'entry' => 'ad', 'free_reason' => 'entry_point']);

    $this->travel($hours - 1)->hours();
    expect(inWs($this->ws, fn () => app(ConversationReader::class)->freeEntryContacts()))->toHaveCount(1);
    $this->travel(2)->hours();
    expect(inWs($this->ws, fn () => app(ConversationReader::class)->freeEntryContacts()))->toBe([]);
})->with(['7 days' => 168, 'a day' => 24]);

it('changes nothing for a status without an end, of another price, or with an end that can\'t be', function (array $status): void {
    ($this->answer)();
    $before = ($this->until)();
    deliver($this->number, $status);
    expect(($this->until)())->toBe($before);
})->with([
    'delivered' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), null, status: 'delivered'),
    'a conversation of 24 hours (v23.0)' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), time() + FREE_DAY, type: 'regular'),
    'free, but not after an ad' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), time() + FREE_DAY, type: 'free_customer_service'),
    'weeks away' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), time() + 30 * FREE_DAY),
    'before the message' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), time() - 60),
    'a time to come' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time() + FREE_DAY, time() + 5 * FREE_DAY),
    'no number (a customer known by a user name only)' => fn (): array => CloudApi::freeEntryStatus('wamid.OUT', time(), time() + 5 * FREE_DAY, to: ''),
]);

it('lets the newest message say it, whatever order the statuses come in', function (): void {
    ($this->answer)(120);
    [$old, $new] = [$this->now + 5 * FREE_DAY, $this->now + 6 * FREE_DAY];
    deliver($this->number, CloudApi::freeEntryStatus('wamid.B', $this->now - 10, $new));
    deliver($this->number, CloudApi::freeEntryStatus('wamid.A', $this->now - 60, $old)); // late: neither shorter
    expect(($this->until)())->toBe($new);
    deliver($this->number, CloudApi::freeEntryStatus('wamid.C', $this->now - 5, $old));  // the newest says it is shorter
    deliver($this->number, CloudApi::freeEntryStatus('wamid.B', $this->now - 10, $new)); // the same again: nor longer
    expect(($this->until)())->toBe($old);

    // both in one batch, the older one last
    $both = CloudApi::freeEntryStatus('wamid.E', $this->now - 1, $new);
    $both['entry'][] = CloudApi::freeEntryStatus('wamid.D', $this->now - 3, $old)['entry'][0];
    deliver($this->number, $both);
    expect(($this->until)())->toBe($new);
});

it('doesn\'t take the end of an ad before for the one the customer came from since', function (): void {
    ($this->answer)();
    $first = $this->now + FREE_DAY;
    deliver($this->number, CloudApi::freeEntryStatus('wamid.OUT1', $this->now, $first));

    $this->travel(3)->days();
    ($this->answer)(10, 'ad-2');
    $guess = ($this->until)();
    expect($guess)->toBeGreaterThan($first + FREE_DAY); // Trik's 72 hours again (from PostgreSQL's own clock)
    deliver($this->number, CloudApi::freeEntryStatus('wamid.LATE', $this->now + 60, $first)); // of a message sent in the first one
    expect(($this->until)())->toBe($guess);

    $second = now()->getTimestamp() + 7 * FREE_DAY;
    deliver($this->number, CloudApi::freeEntryStatus('wamid.OUT2', now()->getTimestamp(), $second));
    expect(($this->until)())->toBe($second);
});

it('finds a merged customer\'s conversation by either number, and nobody else\'s', function (): void {
    ($this->answer)();
    $before = ($this->until)();
    $end = $this->now + 6 * FREE_DAY;
    deliver($this->number, CloudApi::freeEntryStatus('wamid.X', $this->now, $end, to: '201099999999')); // a stranger
    expect(($this->until)())->toBe($before);

    inWs($this->ws, fn () => DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201099999999',
        'merged_into_id' => DB::table('contacts_contacts')->where('phone', '201012345678')->value('id'), 'merged_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    deliver($this->number, CloudApi::freeEntryStatus('wamid.X', $this->now, $end, to: '201099999999'));
    expect(($this->until)())->toBe($end);
});

it('costs one statement for a batch, however many statuses say an end, and none for a batch without one', function (): void {
    ($this->answer)();
    $statements = 0;
    DB::listen(function (QueryExecuted $q) use (&$statements): void {
        $statements++;
    });
    $batch = function (bool $free): array {
        $payload = CloudApi::freeEntryStatus('wamid.0', $this->now, $this->now + 5 * FREE_DAY, type: $free ? 'free_entry_point' : 'regular');
        foreach (range(1, 50) as $i) {
            $payload['entry'][] = CloudApi::freeEntryStatus("wamid.{$i}", $this->now, $this->now + 5 * FREE_DAY, to: '2010'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), type: $free ? 'free_entry_point' : 'regular')['entry'][0];
        }

        return $payload;
    };
    deliver($this->number, $batch(false));
    $without = $statements;
    $statements = 0;
    deliver($this->number, $batch(true));
    expect($statements)->toBe($without + 1)->and(($this->until)())->toBe($this->now + 5 * FREE_DAY);
});

it('reads the end where the pricing is in another status', function (): void {
    $payload = CloudApi::freeEntryStatus('wamid.OUT', 1_764_150_300, 1_764_150_300 + FREE_DAY);
    unset($payload['entry'][0]['changes'][0]['value']['statuses'][0]['pricing']);
    expect((new CloudApiPayloadParser)->parse($payload)[0]->freeUntil)->toBe(1_764_150_300 + FREE_DAY);
    $payload['entry'][0]['changes'][0]['value']['statuses'][0]['conversation']['origin']['type'] = 'service';
    expect((new CloudApiPayloadParser)->parse($payload)[0]->freeUntil)->toBeNull();
});
