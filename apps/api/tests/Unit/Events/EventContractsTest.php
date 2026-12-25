<?php

declare(strict_types=1);

use App\Support\Events\OutboxEvent;
use Illuminate\Support\Str;
use Modules\Orders\Application\Events\OrderConfirmed;
use Modules\Payments\Application\Events\DepositPaid;
use Tests\Support\JsonSchemaLite;

/*
 * Every event written to the outbox matches its contract in packages/contracts/events (#29): the envelope and the
 * data, checked against the JSON Schema. A contract without a producer is listed here on purpose.
 */

/** @return array<string, mixed> */
function eventSchema(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 5).'/packages/contracts/events/'.$name.'.schema.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<string, OutboxEvent> */
function producedEvents(): array
{
    $ws = (string) Str::uuid7();
    $order = (string) Str::uuid7();

    return [
        'order.confirmed.v1 by an agent' => new OrderConfirmed($ws, $order, 'agent', (string) Str::uuid7()),
        'order.confirmed.v1 on WhatsApp' => new OrderConfirmed($ws, $order, 'whatsapp'),
        'deposit.paid.v1' => new DepositPaid($ws, $order, (string) Str::uuid7(), 'paymob', 25000, 'EGP', 'PMB-123'),
        'deposit.paid.v1 without a reference' => new DepositPaid($ws, $order, (string) Str::uuid7(), 'fawry', 10000, 'EGP'),
    ];
}

it('produces envelopes that match their JSON Schema', function (string $label): void {
    $event = producedEvents()[$label];
    $envelope = json_decode((string) json_encode($event->toContract()), true); // as it is stored and sent
    $errors = JsonSchemaLite::errors($envelope, eventSchema($envelope['schema']));

    expect($errors)->toBe([])
        ->and(Str::isUuid($envelope['event_id']))->toBeTrue()
        ->and($event->aggregateId())->not->toBe('');
})->with(array_keys(producedEvents()));

it('has a producer for each contract, or says why not', function (): void {
    $files = array_map(fn (string $f): string => basename($f, '.schema.json'), glob(dirname(__DIR__, 5).'/packages/contracts/events/*.schema.json') ?: []);
    $produced = array_unique(array_map(fn (OutboxEvent $e): string => $e->toContract()['schema'], producedEvents()));
    // message.received.v1 needs the conversation, which the inbox makes in the webhook batch: it joins the outbox
    // with the Go intake (ADR 0010), not on the PHP hot path (docs/architecture/notes/2026-12-outbox.md)
    // whatsapp.send_batch.v1 doesn't go through the outbox: WhatsApp/tests/Unit/SendBatchRecordTest.php checks its producer
    $pending = ['message.received.v1', 'whatsapp.send_batch.v1'];

    expect(array_values(array_diff($files, $produced, $pending)))->toBe([])
        ->and($files)->toContain('order.confirmed.v1', 'deposit.paid.v1');
});

it('catches a payload that breaks the contract', function (): void {
    $envelope = (new OrderConfirmed((string) Str::uuid7(), (string) Str::uuid7(), 'pigeon'))->toContract();

    expect(JsonSchemaLite::errors($envelope, eventSchema('order.confirmed.v1')))->toContain('$.data.channel: must be one of ["whatsapp","call","sms","agent"]')
        ->and(JsonSchemaLite::errors([...$envelope, 'occurred_at' => 'yesterday'], eventSchema('order.confirmed.v1')))->toContain('$.occurred_at: must be an RFC 3339 date-time');
});
