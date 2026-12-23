<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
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
    $this->send = fn (string $name, string $key, array $headers = [], ?string $number = null, string $language = 'ar') => inboxAs([...($headers ?: $this->owner['headers']), 'Idempotency-Key' => $key])
        ->postJson('/v1/whatsapp/numbers/'.($number ?? $this->number->id).'/messages', ['to' => '01012345678', 'type' => 'template', 'template' => ['name' => $name, 'language' => $language]]);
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
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/numbers/{$this->number->id}/templates", [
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

    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/numbers/{$this->number->id}/templates/order_followup")->assertNoContent();
    ($this->send)('order_followup', 'd-2')->assertUnprocessable()->assertJsonPath('code', 'template-not-approved');
});

it('takes every approved category through the messages API (the inbox is narrower)', function (): void {
    ($this->approve)('login_code', 'authentication', 'approved');
    ($this->send)('login_code', 'a-1')->assertStatus(202);
});

it('answers 503 when the provider cannot be asked and the cache doesn\'t show the template as approved', function (): void {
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

it('matches the language code exactly as the template is registered (Meta does), not a look-alike spelling', function (): void {
    ($this->approve)('order_followup', language: 'en_US');

    foreach (['en-us', 'en_us', 'EN_US', 'en'] as $i => $code) {
        ($this->send)('order_followup', "x-{$i}", language: $code)->assertUnprocessable()->assertJsonPath('code', 'template-not-approved');
    }
    ($this->send)('order_followup', 'x-ok', language: 'en_US')->assertStatus(202);
    Queue::assertPushed(SendOutgoingMessage::class, 1);
});

it('refuses a template name with a trailing new line (`\\z`, not `$`: the rule for sends and for creating)', function (): void {
    // TrimStrings removes it from HTTP input first; the rule holds on its own
    $send = fn (string $name) => Validator::make(['type' => 'template', 'template' => ['name' => $name, 'language' => 'ar']], OutgoingMessages::rules());

    expect($send("order_followup\n")->fails())->toBeTrue()
        ->and($send('order_followup')->fails())->toBeFalse()
        ->and(preg_match(OutgoingMessages::TEMPLATE_NAME, "new_one\n"))->toBe(0)
        ->and(preg_match(OutgoingMessages::TEMPLATE_NAME, 'new_one'))->toBe(1);
});

it('gives a send\'s template lookup 10 seconds in all (503, not stored), the listing 20', function (): void {
    ($this->approve)('order_followup');
    $this->fake->templatesTakeSeconds = 12; // a large WABA on a slow day

    ($this->send)('order_followup', 'b-1')->assertStatus(503)->assertJsonPath('code', 'templates-unavailable')->assertHeader('Retry-After', '30');
    Queue::assertNothingPushed();

    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk()->assertJsonCount(1, 'data');
    expect($this->fake->templateDeadlines)->toBe([NumberTemplates::SEND_BUDGET_SECONDS, NumberTemplates::LIST_BUDGET_SECONDS]);

    // the retry with the same key runs again (the 503 wasn't stored) and sends from the cache the listing filled
    ($this->send)('order_followup', 'b-1')->assertStatus(202);
    expect($this->fake->templateListings)->toBe(2);
});

it('answers 503 on the listing when the provider is slow or down for a moment', function (): void {
    $this->fake->templatesTakeSeconds = 25;
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")
        ->assertStatus(503)->assertJsonPath('code', 'templates-unavailable');

    $this->fake->templatesTakeSeconds = 0;
    $this->fake->templatesFailure = new ProviderRequestFailed('Service unavailable', true, 503);
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertStatus(503);
});

it('shares one lookup between concurrent sends: a send waits for the running one and reads what it stored', function (): void {
    ($this->approve)('order_followup');
    $key = "whatsapp:templates:{$this->number->id}";
    $other = cache()->lock("{$key}:refresh", 15);
    expect($other->get())->toBeTrue(); // another send's lookup is running

    // it finishes while this send waits
    Sleep::fake(syncWithCarbon: true);
    Sleep::whenFakingSleep(function () use ($other): void {
        if (! cache()->has('whatsapp:templates:'.$this->number->id)) {
            app(NumberTemplates::class)->fresh($this->number);
            $other->release();
        }
    });

    ($this->send)('order_followup', 'k-1')->assertStatus(202);
    expect($this->fake->templateListings)->toBe(1); // the other send's lookup only
});

it('answers 503 when another send\'s lookup outlasts this send\'s 10 seconds, without asking the provider', function (): void {
    ($this->approve)('order_followup');
    expect(cache()->lock("whatsapp:templates:{$this->number->id}:refresh", 15)->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);

    ($this->send)('order_followup', 'k-2')->assertStatus(503)->assertJsonPath('code', 'templates-unavailable');
    expect($this->fake->templateListings)->toBe(0);
});

it('forgets every number on the same WABA when a template is deleted (templates belong to the WABA)', function (): void {
    [$a, $b, $c] = app(TenantContext::class)->run($this->ws, fn (): array => [
        app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-A', ['api_key' => 'k'], 'WABA-1'),
        app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-B', ['api_key' => 'k'], 'WABA-1'),
        app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-C', ['api_key' => 'k'], 'WABA-2'),
    ]);
    ($this->approve)('order_followup');
    foreach ([$a, $b, $c] as $i => $n) {
        ($this->send)('order_followup', "w-{$i}", number: $n->id)->assertStatus(202);
    }

    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/numbers/{$a->id}/templates/order_followup")->assertNoContent();

    expect(cache()->has("whatsapp:templates:{$a->id}"))->toBeFalse()
        ->and(cache()->has("whatsapp:templates:{$b->id}"))->toBeFalse()
        ->and(cache()->has("whatsapp:templates:{$c->id}"))->toBeTrue();
    ($this->send)('order_followup', 'w-b', number: $b->id)->assertUnprocessable()->assertJsonPath('code', 'template-not-approved');
});

it('sends a newly approved template from two requests at once with one provider call, and a slow-provider retry sends once', function (): void {
    ($this->approve)('fresh_one');
    $lock = cache()->lock("whatsapp:templates:{$this->number->id}:refresh", 15);
    expect($lock->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);
    Sleep::whenFakingSleep(function () use ($lock): void {
        if (! cache()->has('whatsapp:templates:'.$this->number->id)) {
            app(NumberTemplates::class)->fresh($this->number);
            $lock->release();
        }
    });

    ($this->send)('fresh_one', 'c-1')->assertStatus(202);
    ($this->send)('fresh_one', 'c-2')->assertStatus(202); // the second reads the stored entry
    expect($this->fake->templateListings)->toBe(1);
    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(2));
});

it('stores nothing for a send that timed out on a cold provider, so the retry sends exactly one message', function (): void {
    ($this->approve)('cold_one');
    $this->fake->templatesTakeSeconds = 12;
    ($this->send)('cold_one', 'r-1')->assertStatus(503);
    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(0));

    $this->fake->templatesTakeSeconds = 0;
    $first = ($this->send)('cold_one', 'r-1')->assertStatus(202);
    $again = ($this->send)('cold_one', 'r-1')->assertStatus(202);
    expect($again->json('data.id') ?? $again->json('id'))->toBe($first->json('data.id') ?? $first->json('id'));
    inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(1));
});

it('keeps template lists and deletes inside the workspace and behind permission', function (): void {
    $stranger = ownerWithWorkspace('Other Store');
    inboxAs($stranger['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertNotFound();
    inboxAs($stranger['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/numbers/{$this->number->id}/templates/x")->assertNotFound();
    ($this->approve)('order_followup');
    ($this->send)('order_followup', 'i-1', $stranger['headers'])->assertNotFound();
});
