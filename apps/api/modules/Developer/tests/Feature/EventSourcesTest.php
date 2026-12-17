<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/DeveloperHelpers.php';
require_once dirname(__DIR__, 3).'/Automations/tests/AutomationsHelpers.php';

/** Every event's type, in the order Trik sent them. @return list<array<string, mixed>> */
function devEvents(array $received, ?string $prefix = null): array
{
    $all = array_map(fn (string $b): array => json_decode($b, true), $received);

    return array_values(array_filter($all, fn (array $e): bool => $prefix === null || str_starts_with($e['type'], $prefix)));
}

beforeEach(function (): void {
    devSetUp();
    Queue::fake([SendOutgoingMessage::class]);
    $this->received = [];
    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $test->received[] = $r->body();

        return Http::response('', 200);
    });
});

it('sends conversation, message and contact events from the inbox', function (): void {
    $owner = ownerWithWorkspace('Inbox Events');
    inboxAs($owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/in', 'events' => ['conversation.*', 'message.received', 'contact.*']])->assertCreated();
    $number = inWs($owner['workspace'], fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-EV1', ['api_key' => 'k']));
    deliver($number, customerWrites(text: 'عايز أطلب', id: 'wamid.'.Str::random(8), pnid: 'PNID-EV1'));

    $types = array_column(devEvents($this->received), 'type');
    expect($types)->toContain('contact.created', 'conversation.opened', 'message.received');
    $message = devEvents($this->received, 'message.')[0]['data']['message'];
    expect($message['text'])->toBe('عايز أطلب')->and($message['from'])->toBe('201012345678')->and($message['contact_id'])->toBeString();

    $conversation = (string) inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    inboxAs($owner['headers'])->patchJson("/v1/inbox/conversations/{$conversation}", ['assignee_id' => $agent['user']->id])->assertOk();
    inboxAs($owner['headers'])->patchJson("/v1/inbox/conversations/{$conversation}", ['status' => 'closed'])->assertOk();
    $conv = devEvents($this->received, 'conversation.');
    expect(array_column($conv, 'type'))->toBe(['conversation.opened', 'conversation.assigned', 'conversation.closed'])
        ->and($conv[1]['data']['conversation']['assignee_id'])->toBe($agent['user']->id)
        ->and($conv[2]['data']['conversation']['id'])->toBe($conversation);

    $contact = $message['contact_id'];
    inboxAs($owner['headers'])->patchJson("/v1/contacts/{$contact}", ['name' => 'Mona Ali'])->assertOk();
    inboxAs($owner['headers'])->putJson("/v1/contacts/{$contact}/block", ['reason' => 'spam'])->assertSuccessful();
    $updates = devEvents($this->received, 'contact.updated');
    expect($updates)->toHaveCount(2)->and($updates[0]['data']['contact']['name'])->toBe('Mona Ali')->and($updates[1]['data']['change'])->toBe('blocked');
});

it('sends automation run events', function (): void {
    $a = autoWorkspace('Auto Events');
    inboxAs($a['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/in', 'events' => ['automation.*']])->assertCreated();
    autoLive($a['headers'], [
        'trigger' => ['type' => 'keyword', 'keywords' => ['price'], 'match' => 'word'], 'settings' => ['purpose' => 'utility'],
        'steps' => [['id' => 'answer', 'type' => 'send_text', 'text' => ['ar' => 'تفضل', 'en' => 'Here you go']]],
    ], 'Price');
    autoWrites($a['number'], '201011110001', 'price?');
    autoTick($a['ws']);

    $runs = devEvents($this->received, 'automation.');
    expect($runs)->not->toBeEmpty()->and($runs[0]['type'])->toBeIn(['automation.run_completed', 'automation.run_failed'])
        ->and($runs[0]['data']['run']['automation_id'])->toBeString();
});

it('sends nothing to a subscription that did not ask for the event', function (): void {
    $owner = ownerWithWorkspace('Quiet');
    inboxAs($owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/in', 'events' => ['campaign.*']])->assertCreated();
    $number = inWs($owner['workspace'], fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-EV2', ['api_key' => 'k']));
    deliver($number, customerWrites(id: 'wamid.'.Str::random(8), pnid: 'PNID-EV2'));
    expect($this->received)->toBe([]);
});
