<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Queue;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

/*
 * The check every template send from a person passes (NumberTemplates): approved on the number, from a cache the
 * listing fills (5 minutes per number), looked up again for a name the cache doesn't show as approved (at most every
 * 30 s), and the `template-sends` limit per workspace (TemplateSendLimit). Through the messages API, on a Fake number.
 */

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = app(TenantContext::class)->run($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    $this->fake = app(FakeWhatsApp::class);
    $this->approve = fn (string $name, string $category = 'utility', string $status = 'APPROVED', string $language = 'ar') => $this->fake->templates[$name] = new Template($name, $language, $status, $category, [['type' => 'BODY', 'text' => 'Hi {{1}}']]);
    $this->send = fn (string $name, string $key, array $headers = [], ?string $number = null) => inboxAs([...($headers ?: $this->owner['headers']), 'Idempotency-Key' => $key])
        ->postJson('/v1/whatsapp/numbers/'.($number ?? $this->number->id).'/messages', ['to' => '01012345678', 'type' => 'template', 'template' => ['name' => $name, 'language' => 'ar']]);
});

it('sends from the cache the listing filled, without asking the provider again', function (): void {
    ($this->approve)('order_followup');
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk();
    expect($this->fake->templateListings)->toBe(1);

    ($this->send)('order_followup', 'c-1')->assertStatus(202);
    ($this->send)('order_followup', 'c-2')->assertStatus(202);
    expect($this->fake->templateListings)->toBe(1);

    // a cold cache asks once, then answers from it
    cache()->forget("whatsapp:templates:{$this->number->id}");
    ($this->send)('order_followup', 'c-3')->assertStatus(202);
    ($this->send)('order_followup', 'c-4')->assertStatus(202);
    expect($this->fake->templateListings)->toBe(2);
    Queue::assertPushed(SendOutgoingMessage::class, 4);
});

it('refuses a pending template, and sends it once approved (looked up again after 30 seconds, not before)', function (): void {
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/templates", [
        'name' => 'order_followup', 'language' => 'ar', 'category' => 'utility', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
    ])->assertCreated();

    ($this->send)('order_followup', 'p-1')->assertUnprocessable()
        ->assertJsonPath('code', 'template-not-approved')
        ->assertJsonPath('template.status', 'pending');

    // Meta approves it; a flood of retries within 30 s doesn't reach the provider
    ($this->approve)('order_followup');
    ($this->send)('order_followup', 'p-2')->assertUnprocessable();
    ($this->send)('not_a_template', 'p-3')->assertUnprocessable();
    expect($this->fake->templateListings)->toBe(1);

    $this->travel(31)->seconds();
    ($this->send)('order_followup', 'p-4')->assertStatus(202);
    expect($this->fake->templateListings)->toBe(2);
    inWs($this->ws, fn () => expect(Message::query()->count())->toBe(1));
});

it('forgets the cache when a template is deleted through Trik', function (): void {
    ($this->approve)('order_followup');
    ($this->send)('order_followup', 'd-1')->assertStatus(202);

    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$this->number->id}/templates/order_followup")->assertNoContent();
    ($this->send)('order_followup', 'd-2')->assertUnprocessable()->assertJsonPath('code', 'template-not-approved');
});

it('takes every approved category through the messages API (the inbox is narrower)', function (): void {
    ($this->approve)('login_code', 'authentication', 'approved');
    ($this->send)('login_code', 'a-1')->assertStatus(202);
});

it('answers 503 when the provider cannot be asked and nothing is cached', function (): void {
    $this->fake->templatesFailure = new ProviderRequestFailed('Service unavailable', true, 503);

    ($this->send)('order_followup', 'u-1')->assertStatus(503)
        ->assertJsonPath('code', 'templates-unavailable')
        ->assertHeader('Retry-After', '30');
    Queue::assertNothingPushed();

    // the answer wasn't stored under the key: the retry goes through once the provider is back
    $this->fake->templatesFailure = null;
    ($this->approve)('order_followup');
    ($this->send)('order_followup', 'u-1')->assertStatus(202);
});

it('counts template sends per workspace: not text messages, not another workspace\'s', function (): void {
    config(['trik.whatsapp.template_sends_per_minute' => 1]);
    ($this->approve)('order_followup');

    ($this->send)('order_followup', 'l-1')->assertStatus(202);
    ($this->send)('order_followup', 'l-2')->assertStatus(429)->assertJsonPath('code', 'rate-limited');
    // an unknown name counts too (it may cost a provider call), and is refused by the limit first
    ($this->send)('not_a_template', 'l-3')->assertStatus(429);

    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'l-text'])
        ->postJson("/v1/whatsapp/numbers/{$this->number->id}/messages", ['to' => '01012345678', 'type' => 'text', 'text' => 'hi'])
        ->assertStatus(202);

    $other = ownerWithWorkspace('Other Store');
    $theirs = app(TenantContext::class)->run($other['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-2', ['api_key' => 'k']));
    ($this->send)('order_followup', 'o-1', $other['headers'], $theirs->id)->assertStatus(202);
    ($this->send)('order_followup', 'o-2', $other['headers'], $theirs->id)->assertStatus(429);
});
