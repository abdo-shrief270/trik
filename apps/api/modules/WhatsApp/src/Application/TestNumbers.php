<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The workspace's test number (#268): a sandbox number on the Lab provider (ADR 0014), so templates and flows can be
 * tried before real customers see them. Nothing it sends reaches WhatsApp (the provider never calls anyone, the
 * registry's fence keeps it on the Lab provider); templates submitted on it are approved at once. "A customer writes"
 * goes through the real webhook intake, so the inbox, auto-replies and confirmations run as they would. One per
 * workspace; it doesn't count against the number limit, is never the workspace's default number, and is flagged
 * (`test: true`) wherever a number appears.
 */
final class TestNumbers
{
    public const string LABEL = 'Test number';

    public function __construct(private readonly ConnectNumber $connect, private readonly AcceptWebhook $webhooks) {}

    /** @return array{number: WhatsAppNumber, created: bool} */
    public function ensure(): array
    {
        return DB::transaction(function (): array {
            $existing = WhatsAppNumber::query()->where('is_test', true)->lockForUpdate()->first();
            if ($existing !== null && $existing->status === 'active') {
                return ['number' => $existing, 'created' => false];
            }
            $number = $existing !== null
                ? $this->connect->handle(Provider::Lab, $existing->external_id, [], $existing->waba_id, $existing->display_phone_number, test: true)
                : $this->connect->handle(Provider::Lab, 'test-'.Str::lower(Str::random(16)), [], 'test-waba', null, test: true);
            $number->forceFill(['label' => $number->label ?? self::LABEL, 'webhook_verified_at' => now()])->save();

            return ['number' => $number, 'created' => true];
        });
    }

    public function find(): ?WhatsAppNumber
    {
        return WhatsAppNumber::query()->where('is_test', true)->where('status', 'active')->first();
    }

    /** A customer writes to the test number: a Cloud API delivery through the real intake. Returns the message id. */
    public function inbound(WhatsAppNumber $number, PhoneNumber $from, string $text, ?string $name = null): string
    {
        $id = 'wamid.test.'.Str::lower(Str::random(24));
        $this->webhooks->handle($number->id, Provider::Lab, ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => (string) $number->waba_id,
            'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => (string) $number->display_phone_number, 'phone_number_id' => $number->external_id],
                'contacts' => [['wa_id' => $from->digits, 'profile' => ['name' => $name ?? 'Test customer']]],
                'messages' => [['from' => $from->digits, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
            ]]],
        ]]]);

        return $id;
    }
}
