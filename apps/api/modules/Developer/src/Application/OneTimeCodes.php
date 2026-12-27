<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Developer\ApiCaller;
use App\Support\Http\Problem;
use App\Support\Messaging\SmsSender;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Queue\StoredJobs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Developer\Application\Jobs\SendCodeBySms;
use Modules\Developer\Domain\OneTimeCode;
use Modules\Developer\Infrastructure\Models\OtpCode;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * One-time codes (#287): send a login code through an approved AUTHENTICATION template (or by SMS), then verify it.
 *  - The code comes from a CSPRNG and is stored only as an HMAC (keyed from APP_KEY, the row id in it). The message log
 *    keeps the template with the code masked; the send job is encrypted on the queue. The code is never logged.
 *  - TTL (10 minutes), 5 attempts per code (then it is `failed`), a new code to the same phone at most every 30
 *    seconds and 5 an hour (all keys of the workspace), 30 a minute per key and 30 a minute per caller IP (every key
 *    and workspace: a set of keys or a script can't fan out from one address), 60 checks a minute per caller IP;
 *    blocked customers get nothing.
 *  - `sms_fallback`: when WhatsApp reports the message failed (the number isn't on WhatsApp…), a NEW code goes by SMS
 *    (the hashed one can't be sent again) and replaces the first. SMS goes through App\Support\Messaging\SmsSender
 *    (the fake sender until an SMS provider is connected).
 *  - A sandbox key (`trk_test_…`) sends nothing; its code is always 000000.
 * Call inside the workspace.
 */
final class OneTimeCodes
{
    public function __construct(
        private readonly SendMessage $sender,
        private readonly NumberTemplates $templates,
        private readonly NumberDirectory $numbers,
        private readonly BlockedNumbers $blocked,
        private readonly SmsSender $sms,
        private readonly StoredJobs $jobs,
    ) {}

    /**
     * @param  array{to: string, channel?: string, language?: string, sms_fallback?: bool, number_id?: string|null, template?: array{name: string, language: string}|null}  $data
     * @return array<string, mixed>
     */
    public function send(array $data, ApiCaller $caller, ?string $ip = null): array
    {
        try {
            $phone = PhoneNumber::fromString($data['to'], WorkspaceLocale::localCallingCode());
        } catch (InvalidArgumentException) {
            throw Problem::unprocessable('invalid-phone', 'That is not a valid phone number. Use the international form: +201012345678.');
        }
        $channel = ($data['channel'] ?? 'whatsapp') === 'sms' ? 'sms' : 'whatsapp';
        if ($channel === 'whatsapp' && ! isset($data['template'])) {
            throw Problem::unprocessable('template-required', 'Name the approved authentication template to send the code with.');
        }
        // without an SMS provider nobody waits for a code that never comes (a test key's code is never sent anyway)
        $bySms = $caller->sandbox || $this->sms->usable();
        if ($channel === 'sms' && ! $bySms) {
            throw Problem::conflict('sms-unavailable', 'Codes can\'t be sent by SMS yet. Send this one on WhatsApp.');
        }
        $this->limit('developer-otp:key:'.$caller->keyId, (int) config('developer.otp.per_key_per_minute', 30), 60);
        $this->perIp('send', $ip, (int) config('developer.otp.per_ip_per_minute', 30));
        if ($this->blocked->isBlocked($phone->digits)) {
            throw Problem::conflict('contact-blocked', 'This customer is blocked: nothing automatic is sent to them.');
        }

        $id = (string) Str::uuid7();
        $code = $caller->sandbox ? OneTimeCode::SANDBOX : OneTimeCode::generate((int) config('developer.otp.length', 6));
        $numberId = null;
        $message = null;
        $components = [];
        if ($channel === 'whatsapp') {
            $numberId = $this->number($data['number_id'] ?? null);
            /** @var array{name: string, language: string} $t */
            $t = $data['template'];
            $approved = $this->templates->approvedTemplate($numberId, new TemplateMessage($t['name'], $t['language']), ['authentication']);
            $components = $approved->components;
            $message = self::message($t['name'], $t['language'], $code, $components);
        }

        $row = DB::transaction(function () use ($id, $phone, $code, $channel, $data, $caller, $bySms, $message, $numberId, $components): OtpCode {
            // one sender at a time per phone, so the limits hold under concurrent requests
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['developer-otp:'.$phone->digits]);
            $recent = OtpCode::query()->where('phone', $phone->digits)->where('created_at', '>', now()->subHour())
                ->selectRaw('count(*) as n, max(created_at) as last')->first();
            $last = $recent?->getAttribute('last');
            if ($last !== null && now()->diffInSeconds($last, true) < (int) config('developer.otp.resend_after_seconds', 30)) {
                throw self::tooMany((int) config('developer.otp.resend_after_seconds', 30), 'otp-too-soon', 'A code was just sent to this number. Wait before sending another.');
            }
            if ((int) $recent?->getAttribute('n') >= (int) config('developer.otp.per_phone_per_hour', 5)) {
                throw self::tooMany(3600, 'otp-phone-limit', 'Too many codes were sent to this number in the last hour.');
            }

            $row = OtpCode::query()->create([
                'id' => $id, 'key_id' => $caller->keyId, 'phone' => $phone->digits, 'code_hash' => OneTimeCode::hash(self::pepper(), $id, $code),
                'channel' => $channel, 'language' => ($data['language'] ?? 'ar') === 'en' ? 'en' : 'ar', 'sms_fallback' => $channel === 'whatsapp' && $bySms && (bool) ($data['sms_fallback'] ?? false), 'sandbox' => $caller->sandbox,
                'status' => 'pending', 'attempts' => 0, 'max_attempts' => (int) config('developer.otp.max_attempts', 5),
                'expires_at' => now()->addSeconds((int) config('developer.otp.ttl_seconds', 600)),
            ]);
            // with the code, so that a code that is stored is always sent; and never after its life
            if (! $caller->sandbox) {
                if ($message !== null && $numberId !== null) {
                    $masked = self::message($message->name, $message->language, str_repeat('•', strlen($code)), $components);
                    $sent = $this->sender->secret($numberId, $phone, $message, $masked, $caller->keyId, $row->expires_at);
                    $row->update(['message_id' => $sent->id]);
                } else {
                    $this->jobs->dispatch(new SendCodeBySms($row->workspace_id, $row->id, $phone->digits, $code));
                }
            }

            return $row;
        });
        Log::info('developer.otp_sent', ['otp' => $row->id, 'channel' => $channel, 'sandbox' => $caller->sandbox]);

        return self::present($row);
    }

    /** @return array<string, mixed> */
    public function verify(string $id, string $code, ApiCaller $caller, ?string $ip = null): array
    {
        $this->perIp('verify', $ip, (int) config('developer.otp.verify_per_ip_per_minute', 60));
        $result = DB::transaction(function () use ($id, $code, $caller): array {
            /** @var OtpCode|null $row */
            $row = Str::isUuid($id) ? OtpCode::query()->whereKey($id)->lockForUpdate()->first() : null;
            if ($row === null || $row->sandbox !== $caller->sandbox) {
                throw Problem::notFound('code-not-found', 'No code with this id.');
            }
            if ($row->status === 'verified') {
                throw Problem::conflict('code-already-used', 'This code was already used.');
            }
            if ($row->status === 'pending' && $row->expires_at->isPast()) {
                $row->update(['status' => 'expired']);
            }
            if ($row->status !== 'pending') {
                throw Problem::make(409, $row->status === 'expired' ? 'code-expired' : 'too-many-attempts', $row->status === 'expired'
                    ? 'This code has expired. Send a new one.' : 'Too many wrong codes. Send a new one.', ['status' => $row->status]);
            }
            if (preg_match('/^\d{4,10}$/', $code) === 1 && hash_equals($row->code_hash, OneTimeCode::hash(self::pepper(), $row->id, $code))) {
                $row->update(['status' => 'verified', 'verified_at' => now(), 'attempts' => $row->attempts + 1]);

                return self::present($row);
            }
            $attempts = $row->attempts + 1;
            $row->update(['attempts' => $attempts, 'status' => $attempts >= $row->max_attempts ? 'failed' : 'pending']);

            // committed with the attempt counted: thrown after the transaction
            return ['_wrong' => true, 'attempts_left' => max(0, $row->max_attempts - $attempts)];
        });

        return self::wrong($result);
    }

    /**
     * WhatsApp said the code's message failed: a new code by SMS when the sender asked for the fallback (the first one
     * is replaced; its hash can't be sent again). Called inside the workspace.
     */
    public function fallBack(string $messageId): void
    {
        if (! $this->sms->usable()) {
            return; // the first code stays valid: its message may still arrive
        }
        $sent = DB::transaction(function () use ($messageId): ?string {
            $row = OtpCode::query()->where('message_id', $messageId)->where('status', 'pending')->lockForUpdate()->first();
            if ($row === null || ! $row->sms_fallback || $row->fell_back_at !== null || $row->expires_at->isPast()) {
                return null;
            }
            $code = OneTimeCode::generate((int) config('developer.otp.length', 6));
            $row->update(['code_hash' => OneTimeCode::hash(self::pepper(), $row->id, $code), 'channel' => 'sms', 'fell_back_at' => now(), 'attempts' => 0,
                'expires_at' => now()->addSeconds((int) config('developer.otp.ttl_seconds', 600))]);

            $this->jobs->dispatch(new SendCodeBySms($row->workspace_id, $row->id, $row->phone, $code));

            return $row->id;
        });
        if ($sent !== null) {
            Log::info('developer.otp_sms_fallback', ['otp' => $sent]);
        }
    }

    /** @return array<string, mixed> */
    public static function present(OtpCode $row): array
    {
        return [
            'id' => $row->id, 'status' => $row->status, 'channel' => $row->channel, 'to' => PersonalDataMask::phone($row->phone),
            'sms_fallback' => $row->sms_fallback, 'attempts_left' => max(0, $row->max_attempts - $row->attempts),
            'expires_at' => $row->expires_at->toIso8601String(), 'verified_at' => $row->verified_at?->toIso8601String(), 'sandbox' => $row->sandbox,
        ];
    }

    /**
     * The template with the code: the body's parameter and, for a copy-code or one-tap button, the button's.
     *
     * @param  list<array<string, mixed>>  $components  the approved template's, as the provider reports them
     */
    private static function message(string $name, string $language, string $code, array $components): TemplateMessage
    {
        $parts = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]]];
        foreach ($components as $c) {
            if (strtoupper((string) ($c['type'] ?? '')) === 'BUTTONS' && is_array($c['buttons'] ?? null) && $c['buttons'] !== []) {
                $parts[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]];
            }
        }

        return new TemplateMessage($name, $language, $parts);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function wrong(array $result): array
    {
        if (($result['_wrong'] ?? false) === true) {
            throw Problem::unprocessable('code-incorrect', 'That code is not right.', ['attempts_left' => $result['attempts_left']]);
        }

        return $result;
    }

    private function number(?string $chosen): string
    {
        if ($chosen !== null) {
            return $this->numbers->isActive($chosen) ? $chosen : throw Problem::unprocessable('number-not-active', 'That WhatsApp number isn\'t connected to this workspace.');
        }

        return $this->numbers->defaultNumberId() ?? throw Problem::conflict('no-number', 'Connect a WhatsApp number first.');
    }

    private function limit(string $key, int $max, int $decay): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw self::tooMany(RateLimiter::availableIn($key), 'rate-limited', 'Too many codes from this key. Slow down.');
        }
        RateLimiter::hit($key, $decay);
    }

    /**
     * Per caller address, across keys and workspaces (the key is a hash: no address is kept in Redis). No address (a
     * console call) is not limited here; the per-key and per-phone limits still hold.
     */
    private function perIp(string $what, ?string $ip, int $max): void
    {
        if ($ip === null || $ip === '') {
            return;
        }
        $key = 'developer-otp:ip:'.$what.':'.hash('sha256', $ip);
        if (RateLimiter::tooManyAttempts($key, max(1, $max))) {
            throw self::tooMany(RateLimiter::availableIn($key), 'rate-limited', 'Too many one-time code requests from this address. Slow down.');
        }
        RateLimiter::hit($key, 60);
    }

    private static function tooMany(int $seconds, string $code, string $detail): Problem
    {
        return new Problem(429, $code, 'Too Many Requests', $detail, [], ['Retry-After' => (string) max(1, $seconds)]);
    }

    private static function pepper(): string
    {
        return hash_hmac('sha256', 'trik-one-time-codes', (string) config('app.key'));
    }
}
