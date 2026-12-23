<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Modules\Orders\Application\RecordOrder;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The command bar (M5): one search, each section by the person's own permissions, inside the workspace. */
beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->box = inboxWithConversation('Search Store'); // Mona, 201012345678
    $this->order = inWs($this->box['workspace'], fn () => app(RecordOrder::class)->handle(powerupOrder('S-77', '01012345678')));
});

it('finds the customer, their conversation and their orders by name, number or phone', function (): void {
    $res = inboxAs($this->box['headers'])->getJson('/v1/search?q=Mona')->assertOk();
    expect($res->json('data.customers.0.name'))->toBe('Mona')->and($res->json('data.customers.0.conversation_id'))->toBe($this->box['conversation'])
        ->and($res->json('data.conversations.0.id'))->toBe($this->box['conversation'])
        ->and($res->json('data.orders.0.number'))->toBe('#S-77');

    // the order number, with or without its #
    inboxAs($this->box['headers'])->getJson('/v1/search?q=S-77')->assertOk()->assertJsonPath('data.orders.0.id', $this->order->id);
    inboxAs($this->box['headers'])->getJson('/v1/search?q='.urlencode('#S-77'))->assertOk()->assertJsonPath('data.orders.0.id', $this->order->id);
    // the phone, as people type it
    inboxAs($this->box['headers'])->getJson('/v1/search?q=01012345')->assertOk()->assertJsonPath('data.customers.0.phone', '201012345678')
        ->assertJsonPath('data.orders.0.id', $this->order->id);
    inboxAs($this->box['headers'])->getJson('/v1/search?q=nobody-here')->assertOk()->assertJsonPath('data.customers', [])->assertJsonPath('data.orders', []);
});

it('shows only the sections a person may see, masks phones and never searches by phone without them', function (): void {
    $marketer = teammate($this->box['workspace'], WorkspaceRole::Marketer); // customers (masked) and orders, no inbox
    $res = inboxAs($marketer['headers'])->getJson('/v1/search?q=Mona')->assertOk();
    expect($res->json('data.conversations'))->toBeNull()->and($res->json('data.customers.0.conversation_id'))->toBeNull()
        ->and($res->json('data.customers.0.phone'))->not->toBe('201012345678')->and($res->json('data.orders'))->toHaveCount(1);
    // a phone prefix finds nothing for them (it would unmask the number digit by digit)
    inboxAs($marketer['headers'])->getJson('/v1/search?q=01012345')->assertOk()->assertJsonPath('data.customers', [])->assertJsonPath('data.orders', []);
});

it('stays inside the workspace, validates and is behind its flag', function (): void {
    $other = inboxWithConversation('Other Store', '201077777777');
    inboxAs($other['headers'])->getJson('/v1/search?q=Mona')->assertOk()->assertJsonPath('data.orders', [])
        ->assertJsonMissing(['id' => $this->box['conversation']]);
    inboxAs($other['headers'])->getJson('/v1/search?q=S-77')->assertOk()->assertJsonPath('data.orders', []);

    inboxAs($this->box['headers'])->getJson('/v1/search?q=a')->assertUnprocessable();
    inboxAs($this->box['headers'])->getJson('/v1/search?q=Mona&limit=50')->assertUnprocessable();
    config(['trik.search.per_minute' => 1]);
    inboxAs($this->box['headers'])->getJson('/v1/search?q=Mona')->assertOk();
    inboxAs($this->box['headers'])->getJson('/v1/search?q=Mona')->assertStatus(429)->assertJsonPath('code', 'too-many-searches');
    config(['trik.features.command_bar' => 'none']);
    inboxAs($this->box['headers'])->getJson('/v1/search?q=Mona')->assertNotFound();
});
