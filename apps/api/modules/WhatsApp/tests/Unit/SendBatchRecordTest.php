<?php

declare(strict_types=1);

use Modules\WhatsApp\Application\Dispatcher\SendBatch;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\SendTag;
use Modules\WhatsApp\Infrastructure\Providers\CloudApiPayload;
use Tests\Support\JsonSchemaLite;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The records for the Go dispatcher (ADR 0017): packages/contracts/fixtures/whatsapp.send_batch.v1.json holds one and the
 * requests it becomes; services/internal/dispatch/batch_test.go checks the other side of it.
 */

/** @return array<string, mixed> */
function sendBatchContract(string $path): array
{
    return (array) json_decode((string) file_get_contents(base_path('../../packages/contracts/'.$path)), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array{template: TemplateMessage, sends: list<object{id: string, created_at: string, contact_phone: string}>, personal: callable(string): list<array<string, mixed>>} */
function sendBatchInput(): array
{
    $fixture = sendBatchContract('fixtures/whatsapp.send_batch.v1.json');
    $data = $fixture['record']['data'];
    $times = [$data['created_to'], $data['created_from'], $data['created_to']];

    return [
        'template' => new TemplateMessage($data['template']['name'], $data['template']['language']['code'], $data['template']['components']),
        'sends' => array_map(fn (array $r, string $at): object => (object) ['id' => $r['id'], 'created_at' => $at, 'contact_phone' => $r['phone']], $fixture['requests'], $times),
        'personal' => fn (string $phone): array => collect($fixture['requests'])->firstWhere('phone', $phone)['body']['template']['components'],
    ];
}

it('writes the record of the contract, without a phone number', function (): void {
    ['record' => $expected, 'requests' => $requests] = sendBatchContract('fixtures/whatsapp.send_batch.v1.json');
    ['template' => $template, 'sends' => $sends, 'personal' => $personal] = sendBatchInput();
    $d = $expected['data'];
    $make = fn (?callable $components): array => SendBatch::records($expected['workspace_id'], 1, $d['number_id'], $d['broadcast_id'], $d['lease'], $template, $sends, $components);

    [$shared] = $make(null);
    $value = json_decode((string) json_encode($shared['value']), true);
    expect($shared['key'])->toBe($d['number_id'])
        ->and(JsonSchemaLite::errors($value, sendBatchContract('events/whatsapp.send_batch.v1.schema.json')))->toBe([])
        ->and(JsonSchemaLite::errors($expected, sendBatchContract('events/whatsapp.send_batch.v1.schema.json')))->toBe([])
        ->and([...$value['data'], 'sends' => null])->toEqual([...$d, 'sends' => null])
        ->and($value['data']['sends'])->toBe(array_map(fn (array $r): array => ['id' => $r['id']], $requests));

    // a customer's own components
    $own = json_decode((string) json_encode($make($personal)[0]['value']), true)['data']['sends'];
    expect($own[1])->toBe($d['sends'][1])
        ->and((string) json_encode($make($personal)[0]['value']))->not->toContain($requests[0]['phone'], $requests[1]['phone'], $requests[2]['phone']);
});

it('is the request PHP sends', function (): void {
    foreach (sendBatchContract('fixtures/whatsapp.send_batch.v1.json')['requests'] as $r) {
        $t = $r['body']['template'];
        expect(CloudApiPayload::message(PhoneNumber::fromString($r['phone']), new TemplateMessage($t['name'], $t['language']['code'], $t['components'])))->toBe($r['body']);
    }
});

it('gives Meta the send\'s id, as the Go dispatcher does', function (): void {
    ['callback_data' => $tag, 'requests' => $requests] = sendBatchContract('fixtures/whatsapp.send_batch.v1.json');
    expect(SendTag::of($requests[0]['id']))->toBe($tag)->and(SendTag::read($tag))->toBe($requests[0]['id'])
        ->and(array_map(SendTag::read(...), [null, '', 'trik:', 'other:'.$requests[0]['id'], $tag."\n", 'trik:x', ['a']]))->each->toBeNull();
});

it('puts at most 200 sends, and at most what Redpanda takes, in one record', function (): void {
    $sends = array_map(fn (int $i): object => (object) ['id' => sprintf('0199f1a0-0000-7000-8000-%012d', $i), 'created_at' => '2026-12-25T10:00:00+00:00', 'contact_phone' => '2010'.$i], range(1, 450));
    $count = fn (array $records): array => array_map(fn (array $r): int => count($r['sends']), $records);
    $template = new TemplateMessage('t', 'ar');

    $plain = SendBatch::records('w', 1, 'n', 'b', '2026-12-25T10:05:00+00:00', $template, $sends);
    expect($count($plain))->toBe([200, 200, 50])->and($plain[0]['value']['data']['template'])->toBe(['name' => 't', 'language' => ['code' => 'ar']]);

    $long = SendBatch::records('w', 1, 'n', 'b', '2026-12-25T10:05:00+00:00', $template, $sends, fn (string $phone): array => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => str_repeat('ا', 2000)]]]]);
    expect(array_sum($count($long)))->toBe(450)->and(max(array_map(fn (array $r): int => strlen((string) json_encode($r['value'], JSON_UNESCAPED_UNICODE)), $long)))->toBeLessThan(420_000);
});
