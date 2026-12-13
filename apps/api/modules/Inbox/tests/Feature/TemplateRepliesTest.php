<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Support\Facades\Http;
use Modules\Identity\Infrastructure\Models\User;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;

/*
 * Templates from the inbox once the 24-hour window has closed (#60), on a System Lab number: the send runs the whole
 * path (validation, the window rule, the queue, the provider registry and its lab fence) and nothing leaves the server.
 */

beforeEach(function (): void {
    Http::preventStrayRequests(); // no BSP, no Meta: a stray call fails the test

    $this->user = User::factory()->create();
    $this->ws = app(SandboxWorkspaces::class)->create('Lab store', $this->user->id)->id;
    $this->headers = [
        'Authorization' => 'Bearer '.$this->user->createToken('t')->plainTextToken,
        ResolveWorkspace::HEADER => $this->ws,
    ];
    $lab = inWs($this->ws, fn (): array => app(LabNumbers::class)->create());
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => WhatsAppNumber::query()->findOrFail($lab['id']));

    // the customer last wrote 25 hours ago, through the lab number's real intake
    test()->flushHeaders()->withHeader('X-Trik-Webhook-Secret', $lab['secret'])
        ->postJson("/webhooks/whatsapp/lab/{$lab['id']}", customerWrites(pnid: $this->number->external_id, minutesAgo: 25 * 60))
        ->assertOk();

    $this->conversation = inboxAs($this->headers)->getJson('/v1/inbox/conversations')->assertOk()->json('data.0');
});

it('sends a template after the window closed through the lab fence, never calling WhatsApp', function (): void {
    expect($this->conversation['window']['open'])->toBeFalse()
        ->and($this->conversation['number_id'])->toBe($this->number->id);

    // the picker's list: the lab number's approved templates
    $names = array_column(inboxAs($this->headers)->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk()->json('data'), 'name');
    expect($names)->toContain('order_confirmation_ar');

    // free text is refused, a template goes out
    inboxAs([...$this->headers, 'Idempotency-Key' => 'tpl-text'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'text', 'text' => 'hi'])
        ->assertStatus(409)->assertJsonPath('code', 'window-closed');

    $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'منى'], ['type' => 'text', 'text' => '1048'], ['type' => 'text', 'text' => '950 ج.م']]]];
    $send = fn () => inboxAs([...$this->headers, 'Idempotency-Key' => 'tpl-1'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", [
            'type' => 'template',
            'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => $components],
        ]);
    $sent = $send()->assertStatus(202)
        ->assertJsonPath('data.number_id', $this->number->id)
        ->assertJsonPath('data.content.template.name', 'order_confirmation_ar')
        ->json('data');
    $id = $sent['id'];
    expect($sent['content']['template']['components'])->toEqual($components); // jsonb: compare as values

    // a retry with the same key is the same message, not a second one
    expect($send()->assertStatus(202)->json('data.id'))->toBe($id);

    $row = inWs($this->ws, fn (): Message => Message::query()->findOrFail($id));
    expect($row->status)->toBe(MessageStatus::Sent)
        ->and($row->provider_message_id)->toStartWith('wamid.lab.')
        ->and(inWs($this->ws, fn (): int => Message::query()->where('direction', 'out')->count()))->toBe(1);
    Http::assertNothingSent();

    // a template doesn't reopen the window: only the customer writing does
    expect(inboxAs($this->headers)->getJson("/v1/inbox/conversations/{$this->conversation['id']}")->json('data.window.open'))->toBeFalse();
});

it('keeps template sends inside the workspace and behind the reply permission', function (): void {
    $body = ['type' => 'template', 'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar']];

    // another workspace's conversation id is not found, whoever asks
    $stranger = ownerWithWorkspace('Other Store');
    inboxAs([...$stranger['headers'], 'Idempotency-Key' => 'x-1'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", $body)
        ->assertNotFound();
    inboxAs($stranger['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertNotFound();

    // a role without the reply permission can't send one
    $viewer = teammate($this->ws, WorkspaceRole::Custom);
    inboxAs([...$viewer['headers'], 'Idempotency-Key' => 'x-2'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", $body)
        ->assertForbidden();

    // an agent can: reply and templates.view are both in the agent role
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk();
    inboxAs([...$agent['headers'], 'Idempotency-Key' => 'x-3'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", $body)
        ->assertStatus(202);

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(1));
    inWs($stranger['workspace'], fn () => expect(Message::query()->count())->toBe(0));
    Http::assertNothingSent();
});

it('refuses a template without a name or language', function (): void {
    inboxAs([...$this->headers, 'Idempotency-Key' => 'v-1'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'template', 'template' => ['components' => []]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['template.name', 'template.language']);
});

it('refuses template values WhatsApp would reject, before anything is queued', function (array $template, string $field): void {
    inboxAs([...$this->headers, 'Idempotency-Key' => 'bad-'.md5((string) json_encode($template))])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'template', 'template' => $template])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(0));
})->with([
    'a name with markup' => [['name' => '<img src=x onerror=alert(1)>', 'language' => 'ar'], 'template.name'],
    'a name with capitals' => [['name' => 'Order_Confirmation', 'language' => 'ar'], 'template.name'],
    'a new line in a value' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => "Mona\nStreet 9"]]]]], 'template.components.0.parameters.0.text'],
    'a tab in a value' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => "a\tb"]]]]], 'template.components.0.parameters.0.text'],
    'five spaces in a row' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'a     b']]]]], 'template.components.0.parameters.0.text'],
    'a control character' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => "a\u{0000}b"]]]]], 'template.components.0.parameters.0.text'],
    'a value too long' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => str_repeat('a', 32769)]]]]], 'template.components.0.parameters.0.text'],
    'a value that is not text' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => ['x']]]]]], 'template.components.0.parameters.0.text'],
    'a component that is not an object' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => ['body']], 'template.components.0'],
    'a component without a type' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['parameters' => []]]], 'template.components.0'],
    'components as an object' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => ['body' => ['type' => 'body']]], 'template.components'],
    'too many components' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => array_fill(0, 21, ['type' => 'button'])], 'template.components'],
]);

it('passes every Cloud API component field through to WhatsApp untouched', function (): void {
    $components = [
        ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => 'https://example.com/a.jpg']]]],
        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Mona    Ali'], ['type' => 'currency', 'currency' => ['fallback_value' => '950 EGP', 'code' => 'EGP', 'amount_1000' => 950000]]]],
        ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0', 'parameters' => [['type' => 'payload', 'payload' => 'confirm']]],
    ];

    $content = inboxAs([...$this->headers, 'Idempotency-Key' => 'all-fields'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", [
            'type' => 'template',
            'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => $components],
        ])->assertStatus(202)->json('data.content.template');

    expect($content['components'])->toEqual($components)->and($content['language'])->toEqual(['code' => 'ar']);
});
