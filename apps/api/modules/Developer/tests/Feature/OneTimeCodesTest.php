<?php

declare(strict_types=1);

use App\Support\Messaging\SmsSender;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Developer\Application\Jobs\SendCodeBySms;
use Modules\Developer\Application\OneTimeCodes;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\Jobs\SendOutgoingSecretMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\CloudApiPayload;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

const DEV_LOGIN = ['name' => 'login_code', 'language' => 'ar'];

beforeEach(function (): void {
    devSetUp();
    Queue::fake([SendOutgoingMessage::class, SendOutgoingSecretMessage::class]);
    $fake = app(FakeWhatsApp::class);
    $fake->templates['login_code'] = new Template('login_code', 'ar', 'APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{1}} is your code'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Copy']]]]);
    $fake->templates['order_update'] = new Template('order_update', 'ar', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Order {{1}}']]);
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-O1', ['api_key' => 'k']));
    [$this->keyId, $this->key] = devKey($this->owner, ['otp:write']);
    $this->sms = new class implements SmsSender
    {
        /** @var list<array{0: string, 1: string}> */
        public array $sent = [];

        public bool $usable = true;

        public function send(string $phoneDigits, string $text): string
        {
            $this->sent[] = [$phoneDigits, $text];

            return 'sms-'.count($this->sent);
        }

        public function name(): string
        {
            return 'test';
        }

        public function usable(): bool
        {
            return $this->usable;
        }
    };
    app()->instance(SmsSender::class, $this->sms);
});

function devCode(string $key, array $body, ?string $idem = null): TestResponse
{
    return devApi($key, 'POST', 'otp', $body, ['Idempotency-Key' => $idem ?? (string) Str::uuid()]);
}

/** The code in the last WhatsApp job (what Meta would deliver). */
function devSentCode(): string
{
    $code = null;
    Queue::assertPushed(SendOutgoingSecretMessage::class, function (SendOutgoingSecretMessage $job) use (&$code): bool {
        preg_match('/"text":"(\d{6})"/', (string) json_encode(CloudApiPayload::message($job->to, $job->message)), $m);
        $code = $m[1] ?? null;

        return true;
    });

    return (string) $code;
}

it('sends a code through an authentication template and verifies it once', function (): void {
    Log::spy();
    $res = devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.channel', 'whatsapp')->assertJsonPath('data.attempts_left', 5)
        ->assertJsonPath('data.sandbox', false);
    $id = (string) $res->json('data.id');
    $code = devSentCode();
    expect($code)->toMatch('/^\d{6}$/');

    // never stored or logged in clear: the message log shows dots, the code row a keyed hash
    $logged = (string) inWs($this->ws, fn () => DB::table('whatsapp_messages')->value('body'));
    expect(inWs($this->ws, fn () => DB::table('whatsapp_messages')->value('api_key_id')))->toBe($this->keyId);
    expect($logged)->not->toContain($code)->toContain('••••••')
        ->and(json_encode(inWs($this->ws, fn () => DB::table('developer_otp_codes')->first())))->not->toContain('"'.$code.'"');
    Log::shouldNotHaveReceived('info', [Mockery::any(), Mockery::on(fn (array $ctx): bool => str_contains((string) json_encode($ctx), $code))]);

    $wrong = $code === '111111' ? '222222' : '111111';
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $wrong])->assertUnprocessable()->assertJsonPath('code', 'code-incorrect')->assertJsonPath('attempts_left', 4);
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $code])->assertOk()->assertJsonPath('data.status', 'verified');
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $code])->assertConflict()->assertJsonPath('code', 'code-already-used');
});

it('locks a code after five wrong attempts and expires it after ten minutes', function (): void {
    $id = devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->json('data.id');
    $code = devSentCode();
    $wrong = $code === '111111' ? '222222' : '111111';
    for ($i = 0; $i < 4; $i++) {
        devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $wrong])->assertUnprocessable();
    }
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $wrong])->assertUnprocessable()->assertJsonPath('attempts_left', 0);
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $code])->assertConflict()->assertJsonPath('code', 'too-many-attempts');

    $this->travel(31)->seconds();
    $id2 = devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted()->json('data.id');
    $this->travel(11)->minutes();
    devApi($this->key, 'POST', "otp/{$id2}/verify", ['code' => devSentCode()])->assertConflict()->assertJsonPath('code', 'code-expired');
});

it('limits codes per phone and refuses non-authentication templates', function (): void {
    devCode($this->key, ['to' => '+201012345678', 'template' => ['name' => 'order_update', 'language' => 'ar']])->assertUnprocessable();
    devCode($this->key, ['to' => '+201012345678'])->assertUnprocessable()->assertJsonPath('code', 'template-required');
    devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted();
    devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertStatus(429)->assertJsonPath('code', 'otp-too-soon');
    for ($i = 0; $i < 4; $i++) {
        $this->travel(31)->seconds();
        devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted();
    }
    $this->travel(31)->seconds();
    devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertStatus(429)->assertJsonPath('code', 'otp-phone-limit');
});

it('sends by SMS through the SMS interface, and falls back to SMS when WhatsApp fails', function (): void {
    $id = devCode($this->key, ['to' => '+201012345678', 'channel' => 'sms', 'language' => 'en'])->assertAccepted()->assertJsonPath('data.channel', 'sms')->json('data.id');
    expect($this->sms->sent)->toHaveCount(1);
    preg_match('/\d{6}/', $this->sms->sent[0][1], $m);
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $m[0]])->assertOk();

    $this->travel(31)->seconds();
    $id = devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN, 'sms_fallback' => true])->assertAccepted()->json('data.id');
    $first = devSentCode();
    $messageId = (string) inWs($this->ws, fn () => DB::table('developer_otp_codes')->where('id', $id)->value('message_id'));
    inWs($this->ws, fn () => app(OneTimeCodes::class)->fallBack($messageId));
    expect($this->sms->sent)->toHaveCount(2);
    preg_match('/\d{6}/', $this->sms->sent[1][1], $m);
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $first === $m[0] ? 'x' : $first])->assertUnprocessable();
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => $m[0]])->assertOk()->assertJsonPath('data.channel', 'sms');
});

it('uses 000000 in the sandbox and sends nothing; keys of other workspaces see nothing', function (): void {
    [, $test] = devKey($this->owner, ['otp:write'], ['mode' => 'test']);
    $id = devCode($test, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted()->assertJsonPath('data.sandbox', true)->json('data.id');
    Queue::assertNotPushed(SendOutgoingSecretMessage::class);
    devApi($this->key, 'POST', "otp/{$id}/verify", ['code' => '000000'])->assertNotFound();
    devApi($test, 'POST', "otp/{$id}/verify", ['code' => '000000'])->assertOk();

    $live = devCode($this->key, ['to' => '+201011111111', 'template' => DEV_LOGIN])->json('data.id');
    $other = ownerWithWorkspace('Other');
    [, $foreign] = devKey($other, ['otp:write']);
    devApi($foreign, 'POST', "otp/{$live}/verify", ['code' => devSentCode()])->assertNotFound();
    devApi($test, 'POST', "otp/{$live}/verify", ['code' => '000000'])->assertNotFound();
});

it('says so where no SMS goes out, instead of a code that never comes', function (): void {
    $this->sms->usable = false;
    devCode($this->key, ['to' => '+201012345678', 'channel' => 'sms'])->assertStatus(409)->assertJsonPath('code', 'sms-unavailable');
    devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN, 'sms_fallback' => true])->assertAccepted()->assertJsonPath('data.sms_fallback', false);
    expect($this->sms->sent)->toBe([]);
});

it('queues the SMS job encrypted', function (): void {
    expect(in_array(ShouldBeEncrypted::class, class_implements(SendCodeBySms::class), true))->toBeTrue()
        ->and(in_array(ShouldBeEncrypted::class, class_implements(SendOutgoingSecretMessage::class), true))->toBeTrue();
});

it('limits one-time codes per caller address across keys and workspaces, sends and checks', function (): void {
    config(['developer.otp.per_ip_per_minute' => 2, 'developer.otp.verify_per_ip_per_minute' => 3]);
    $other = ownerWithWorkspace('Delta Shop');
    [, $otherKey] = devKey($other, ['otp:write']);

    devCode($this->key, ['to' => '+201012345671', 'channel' => 'sms'])->assertAccepted();
    $id = devCode($otherKey, ['to' => '+201012345672', 'channel' => 'sms'])->assertAccepted()->json('data.id');
    // a third send from the same address, with yet another key and phone: refused
    devCode($this->key, ['to' => '+201012345673', 'channel' => 'sms'])->assertStatus(429)->assertJsonPath('code', 'rate-limited')
        ->assertHeader('Retry-After');
    // another address is not affected
    app('auth')->forgetGuards();
    test()->flushHeaders()->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeaders(['Authorization' => 'Bearer '.$this->key, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/v1/public/otp', ['to' => '+201012345674', 'channel' => 'sms'])->assertAccepted();
    test()->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    // checks: 3 a minute from one address, whatever the code
    for ($i = 0; $i < 3; $i++) {
        devApi($otherKey, 'POST', "otp/{$id}/verify", ['code' => '000001'])->assertUnprocessable();
    }
    devApi($otherKey, 'POST', "otp/{$id}/verify", ['code' => '000001'])->assertStatus(429)->assertJsonPath('code', 'rate-limited');

    $this->travel(61)->seconds();
    devCode($this->key, ['to' => '+201012345675', 'channel' => 'sms'])->assertAccepted();
});

it('doesn\'t send a WhatsApp code after its life', function (): void {
    $this->freezeSecond();
    devCode($this->key, ['to' => '+201012345678', 'template' => DEV_LOGIN])->assertAccepted();
    Queue::assertPushed(SendOutgoingSecretMessage::class, fn (SendOutgoingSecretMessage $job): bool => $job->goodUntil === now()->addSeconds(600)->getTimestamp());
});
