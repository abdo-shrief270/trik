<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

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
    'a vertical tab' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => "a\u{000B}b"]]]]], 'template.components.0.parameters.0.text'],
    'a delete character' => [['name' => 'order_confirmation_ar', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => "a\u{007F}b"]]]]], 'template.components.0.parameters.0.text'],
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

/*
 * Security review of #511 (E-1, E-3, E-4): the template must be approved on the number, authentication templates
 * never go out from the inbox, the sender needs to see templates, and a workspace can't flood its number.
 */

it('refuses a template the number does not have approved in that language, before anything is queued', function (array $template): void {
    inboxAs([...$this->headers, 'Idempotency-Key' => 'na-'.md5((string) json_encode($template))])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'template', 'template' => $template])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'template-not-approved')
        ->assertJsonPath('template.name', $template['name'])
        ->assertJsonPath('template.status', null);

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(0));
    Http::assertNothingSent();
})->with([
    'a name the number does not have' => [['name' => 'not_on_this_number', 'language' => 'ar']],
    'an approved name in another language' => [['name' => 'order_confirmation_ar', 'language' => 'en']],
]);

it('refuses authentication templates from the inbox and sends marketing ones', function (): void {
    // the picker's list fills the cache first: creating templates through Trik must forget it
    inboxAs($this->headers)->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk();
    foreach ([['login_code', 'AUTHENTICATION', '{{1}} is your verification code.'], ['eid_offer', 'marketing', 'Eid offer for {{1}}']] as [$name, $category, $text]) {
        inboxAs($this->headers + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/numbers/{$this->number->id}/templates", [
            'name' => $name, 'language' => 'en', 'category' => $category, 'components' => [['type' => 'BODY', 'text' => $text]],
        ])->assertCreated();
    }
    $send = fn (string $name, string $key) => inboxAs([...$this->headers, 'Idempotency-Key' => $key])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'template', 'template' => [
            'name' => $name, 'language' => 'en', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '493817']]]],
        ]]);

    $send('login_code', 'auth-1')->assertUnprocessable()
        ->assertJsonPath('code', 'template-category-not-allowed')
        ->assertJsonPath('template.category', 'authentication')
        ->assertJsonPath('allowed_categories', ['marketing', 'utility']);
    $send('eid_offer', 'mkt-1')->assertStatus(202)->assertJsonPath('data.content.template.name', 'eid_offer');

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(1));
});

it('needs whatsapp.templates.view to send a template, as it does to list them', function (): void {
    $member = function (array $permissions): array {
        $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Role '.count($permissions), 'permissions' => $permissions]));
        $user = User::factory()->create();
        WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);

        return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveWorkspace::HEADER => $this->ws];
    };
    $body = ['type' => 'template', 'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar']];

    $replier = $member(['inbox.conversations.view', 'inbox.conversations.reply']);
    inboxAs($replier)->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertForbidden();
    inboxAs([...$replier, 'Idempotency-Key' => 'e3-1'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", $body)
        ->assertForbidden()->assertJsonPath('code', 'missing-permission');
    // text replies don't need it (here the window has closed, so the answer is the window's)
    inboxAs([...$replier, 'Idempotency-Key' => 'e3-2'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'text', 'text' => 'hi'])
        ->assertStatus(409)->assertJsonPath('code', 'window-closed');

    $sender = $member(['inbox.conversations.view', 'inbox.conversations.reply', 'whatsapp.templates.view']);
    inboxAs([...$sender, 'Idempotency-Key' => 'e3-3'])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", $body)
        ->assertStatus(202);

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(1));
});

it('limits template sends per workspace, and the same key goes through once the limit has passed', function (): void {
    config(['trik.whatsapp.template_sends_per_minute' => 2]);
    $send = fn (string $key) => inboxAs([...$this->headers, 'Idempotency-Key' => $key])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/messages", ['type' => 'template', 'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar']]);

    $send('lim-1')->assertStatus(202);
    $send('lim-2')->assertStatus(202);
    $limited = $send('lim-3')->assertStatus(429)->assertJsonPath('code', 'rate-limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($limited->json('retry_after'))->toBe((int) $limited->headers->get('Retry-After'));

    // a replay of a send that went out is not a new send, and isn't refused
    $send('lim-1')->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');

    // the refusal wasn't stored under its key: the picker's retry with the same key sends once the minute has passed
    $this->travel(61)->seconds();
    $send('lim-3')->assertStatus(202);

    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(3));
});

it('keeps the System Lab like WhatsApp: its confirmation templates have bodies, and an unknown name fails (132001)', function (): void {
    $list = collect(inboxAs($this->headers)->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk()->json('data'))->keyBy('name');

    // the inbox picker needs a BODY with {{1}}…{{n}} (it showed "Not supported yet" without one)
    expect($list['order_confirmation_ar']['components'][0])->toMatchArray(['type' => 'BODY'])
        ->and($list['order_confirmation_ar']['components'][0]['text'])->toContain('{{1}}', '{{2}}', '{{3}}')
        ->and(array_column($list['order_confirmation_en']['components'][1]['buttons'], 'text'))->toBe(['Confirm', 'Change', 'Cancel'])
        ->and($list['order_confirmation_en']['status'])->toBe('APPROVED');

    $provider = inWs($this->ws, fn () => app(ProviderRegistry::class)->for($this->number->toConnected()));
    expect($provider->send(PhoneNumber::fromString('201012345678'), new TemplateMessage('order_confirmation_en', 'en'))->messageId)->toStartWith('wamid.lab.');
    expect(fn () => $provider->send(PhoneNumber::fromString('201012345678'), new TemplateMessage('order_confirmation_ar', 'en')))
        ->toThrow(fn (ProviderRequestFailed $e) => expect($e->providerCode)->toBe('132001')->and($e->retryable)->toBeFalse());
    Http::assertNothingSent();
});
