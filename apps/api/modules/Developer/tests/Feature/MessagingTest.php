<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

beforeEach(function (): void {
    devSetUp();
    Queue::fake([SendOutgoingMessage::class]);
    $fake = app(FakeWhatsApp::class);
    $fake->templates['order_update'] = new Template('order_update', 'ar', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Order {{1}}']]);
    $fake->templates['summer_sale'] = new Template('summer_sale', 'ar', 'APPROVED', 'MARKETING', [['type' => 'BODY', 'text' => 'Sale!']]);
    $fake->templates['login_code'] = new Template('login_code', 'ar', 'APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{1}}']]);
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-M1', ['api_key' => 'k']));
    [$this->keyId, $this->key] = devKey($this->owner, ['messages:write']);
});

function devSend(string $key, array $body, ?string $idem = null): TestResponse
{
    return devApi($key, 'POST', 'messages', $body, ['Idempotency-Key' => $idem ?? (string) Str::uuid()]);
}

it('sends a text inside the 24-hour window and refuses it outside', function (): void {
    devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'Hi']])->assertConflict()->assertJsonPath('code', 'window-closed');
    deliver($this->number, customerWrites(id: 'wamid.'.Str::random(8), pnid: 'PNID-M1'));
    devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'Your order is on its way']])->assertAccepted()
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.type', 'text')->assertJsonPath('data.window_open', true)
        ->assertJsonPath('data.number_id', $this->number->id)->assertJsonPath('data.to', fn (string $to): bool => ! str_contains($to, '12345678'));
    Queue::assertPushed(SendOutgoingMessage::class, 1);
    expect((bool) inWs($this->ws, fn () => DB::table('whatsapp_messages')->where('direction', 'out')->value('automatic')))->toBeTrue();
});

it('sends approved utility templates, refuses authentication ones and marketing without consent', function (): void {
    devSend($this->key, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['#1001']]])
        ->assertAccepted()->assertJsonPath('data.category', 'utility')->assertJsonPath('data.window_open', false);
    devSend($this->key, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'login_code', 'language' => 'ar', 'params' => ['1']]])->assertUnprocessable();
    devSend($this->key, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'summer_sale', 'language' => 'ar']])->assertConflict()->assertJsonPath('code', 'opted-out');
    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201099999999'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
    devSend($this->key, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'summer_sale', 'language' => 'ar']])->assertAccepted()->assertJsonPath('data.category', 'marketing');
    Queue::assertPushed(SendOutgoingMessage::class, 2);
});

it('refuses blocked customers, bad phones, unknown fields and other workspaces\' numbers', function (): void {
    deliver($this->number, customerWrites(id: 'wamid.'.Str::random(8), pnid: 'PNID-M1'));
    $contact = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->value('id'));
    inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/block", ['reason' => 'spam'])->assertSuccessful();
    devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'x']])->assertConflict()->assertJsonPath('code', 'contact-blocked');
    devSend($this->key, ['to' => 'call me', 'type' => 'text', 'text' => ['body' => 'x']])->assertUnprocessable()->assertJsonPath('code', 'invalid-phone');
    devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'x'], 'workspace_id' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'unknown-fields');

    $other = ownerWithWorkspace('Other');
    $foreign = inWs($other['workspace'], fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-M2', ['api_key' => 'k']));
    devSend($this->key, ['to' => '+201077777777', 'number_id' => $foreign->id, 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['1']]])
        ->assertUnprocessable()->assertJsonPath('code', 'number-not-active');
    Queue::assertNothingPushed();
});

it('needs an Idempotency-Key and answers a retry without sending again', function (): void {
    devApi($this->key, 'POST', 'messages', ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['1']]])
        ->assertStatus(400)->assertJsonPath('code', 'idempotency-key-missing');
    $body = ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['1']]];
    $first = devSend($this->key, $body, 'order-1001-shipped')->assertAccepted()->json('data.id');
    devSend($this->key, $body, 'order-1001-shipped')->assertAccepted()->assertJsonPath('data.id', $first);
    devSend($this->key, [...$body, 'to' => '+201088888888'], 'order-1001-shipped')->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');
    Queue::assertPushed(SendOutgoingMessage::class, 1);
});

it('checks everything and sends nothing in the sandbox', function (): void {
    [, $test] = devKey($this->owner, ['messages:write'], ['mode' => 'test']);
    devSend($test, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'summer_sale', 'language' => 'ar']])->assertConflict()->assertJsonPath('code', 'opted-out');
    devSend($test, ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['1']]])
        ->assertAccepted()->assertJsonPath('data.status', 'sandbox')->assertJsonPath('data.id', null)->assertHeader('Trik-Sandbox', 'true');
    Queue::assertNothingPushed();
    expect(inWs($this->ws, fn () => DB::table('whatsapp_messages')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('contacts_contacts')->count()))->toBe(0);
});

it('limits the messages one key sends a minute', function (): void {
    config(['developer.messages.per_key_per_minute' => 2]);
    [, $test] = devKey($this->owner, ['messages:write'], ['mode' => 'test']);
    $body = ['to' => '+201099999999', 'type' => 'template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['1']]];
    devSend($test, $body)->assertAccepted();
    devSend($test, $body)->assertAccepted();
    devSend($test, $body)->assertStatus(429)->assertJsonPath('code', 'rate-limited')->assertHeader('Retry-After');
    devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'Hi']])->assertConflict()->assertJsonPath('code', 'window-closed');
});

it('records the key that sent each message, for the per-key cost split', function (): void {
    [$secondId, $second] = devKey($this->owner, ['messages:write']);
    deliver($this->number, customerWrites(id: 'wamid.'.Str::random(8), pnid: 'PNID-M1'));
    $first = devSend($this->key, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'One']])->assertAccepted()->json('data.id');
    $other = devSend($second, ['to' => '+201012345678', 'type' => 'text', 'text' => ['body' => 'Two']])->assertAccepted()->json('data.id');

    $keys = inWs($this->ws, fn () => DB::table('whatsapp_messages')->where('direction', 'out')->pluck('api_key_id', 'id')->all());
    expect($keys[$first])->toBe($this->keyId)->and($keys[$other])->toBe($secondId)
        // the customer's own message and the members' replies carry no key
        ->and(inWs($this->ws, fn () => DB::table('whatsapp_messages')->where('direction', 'in')->value('api_key_id')))->toBeNull();
});
