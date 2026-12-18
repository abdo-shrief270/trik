<?php

declare(strict_types=1);

use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

require_once __DIR__.'/../AutomationsHelpers.php';

/** The customer taps a reply button or chooses a list row (#66). */
function autoTaps(WhatsAppNumber $number, string $from, string $replyId, string $kind = 'button_reply'): void
{
    deliver($number, CloudApi::wrap($number->external_id, [
        'contacts' => [['profile' => ['name' => 'Mona Ali'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => 'wamid.'.bin2hex(random_bytes(6)), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
            'interactive' => ['type' => $kind, $kind => ['id' => $replyId, 'title' => strtoupper($replyId)]]]],
    ]));
}

beforeEach(function (): void {
    $this->a = autoWorkspace();
});

it('starts on a chosen button or list row, branches on its id, and answers ahead of keyword rules', function (): void {
    autoLive($this->a['headers'], [
        'trigger' => ['type' => 'button_reply', 'reply_ids' => ['size_m', 'size_l']],
        'steps' => [
            ['id' => 'which', 'type' => 'branch', 'condition' => ['field' => 'message.reply_id', 'op' => 'eq', 'value' => 'size_m'], 'then' => 'm', 'else' => 'l'],
            ['id' => 'm', 'type' => 'send_text', 'text' => ['ar' => 'تمام، مقاس M'], 'next' => null],
            ['id' => 'l', 'type' => 'send_text', 'text' => ['ar' => 'تمام، مقاس L']],
        ],
    ], 'Sizes');
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['size_m', 'M'], 'match' => 'contains'],
        'steps' => [['id' => 'kw', 'type' => 'send_text', 'text' => ['ar' => 'keyword']]]], 'Keyword');

    autoTaps($this->a['number'], '201033330001', 'size_m', 'list_reply');
    autoTaps($this->a['number'], '201033330002', 'size_l');
    autoTaps($this->a['number'], '201033330003', 'other');

    expect(array_map(fn (array $m) => $m['body']['text']['body'], autoSent($this->a['ws'], '201033330001')))->toBe(['تمام، مقاس M'])
        ->and(array_map(fn (array $m) => $m['body']['text']['body'], autoSent($this->a['ws'], '201033330002')))->toBe(['تمام، مقاس L'])
        ->and(collect(autoRuns($this->a['ws']))->map(fn ($r) => json_decode((string) $r->context, true)['reply_id'] ?? null)->filter()->sort()->values()->all())
        ->toBe(['size_l', 'size_m']);
});

it('validates button reply triggers and reply id conditions', function (): void {
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'button_reply', 'reply_ids' => [str_repeat('a', 257)]], 'steps' => [['id' => 's', 'type' => 'stop']]])
        ->assertStatus(422);
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'button_reply', 'reply_ids' => 'size_m'], 'steps' => [['id' => 's', 'type' => 'stop']]])
        ->assertStatus(422);
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'button_reply'], 'steps' => [
        ['id' => 'b', 'type' => 'branch', 'condition' => ['field' => 'message.reply_id', 'op' => 'in', 'value' => ['a', 'b']], 'then' => 's', 'else' => 's'],
        ['id' => 's', 'type' => 'stop'],
    ]])->assertCreated();
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'button_reply'], 'steps' => [
        ['id' => 'b', 'type' => 'branch', 'condition' => ['field' => 'message.reply_id', 'op' => 'gt', 'value' => 'a'], 'then' => 's', 'else' => 's'],
        ['id' => 's', 'type' => 'stop'],
    ]])->assertStatus(422);
});
