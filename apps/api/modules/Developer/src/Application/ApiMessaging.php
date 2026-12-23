<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Developer\ApiCaller;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Modules\Campaigns\Application\CampaignClock;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\OptOutTombstones;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Inbox\Application\ConversationReader;
use Modules\MessageCosts\Application\BudgetGate;
use Modules\MessageCosts\Application\RateCatalog;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The messaging API (#146): a text or an approved template from a connected number, with the rules every automatic
 * message follows (as Automations' messages):
 *  - a blocked customer gets nothing (409 `contact-blocked`);
 *  - free text only inside the 24-hour window (409 `window-closed`): outside it, a template;
 *  - consent: utility to customers who didn't opt out, marketing only to those who opted in (409 `opted-out`); a text's
 *    purpose is `purpose` (utility by default), a template's its category as WhatsApp has it;
 *  - marketing never goes in quiet hours (409 `quiet-hours` with `retry_at`) nor past the budget's hard stop (409
 *    `message-budget-reached`);
 *  - authentication templates only through the one-time code API (422 `template-category-not-allowed`).
 * The message is queued (the send job retries) and marked automatic; a sandbox key checks everything and sends nothing.
 * At most `developer.messages.per_key_per_minute` sends a minute per key (429 `rate-limited`).
 * Call inside the workspace.
 */
final class ApiMessaging
{
    public function __construct(
        private readonly SendMessage $sender,
        private readonly NumberTemplates $templates,
        private readonly NumberDirectory $numbers,
        private readonly ContactDirectory $contacts,
        private readonly ContactConsents $consents,
        private readonly OptOutTombstones $tombstones,
        private readonly ConversationReader $conversations,
        private readonly BudgetGate $budget,
        private readonly CampaignClock $clock,
        private readonly RateCatalog $rates,
    ) {}

    /**
     * @param  array{to: string, number_id?: string|null, type: string, text?: array{body: string}, purpose?: string, template?: array{name: string, language: string, params?: list<string>, components?: list<array<string, mixed>>}}  $data
     * @return array<string, mixed>
     */
    public function send(array $data, ApiCaller $caller): array
    {
        $limiter = 'developer-messages:key:'.$caller->keyId;
        if (RateLimiter::tooManyAttempts($limiter, (int) config('developer.messages.per_key_per_minute', 60))) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many messages from this key. Slow down.', [], ['Retry-After' => (string) max(1, RateLimiter::availableIn($limiter))]);
        }
        RateLimiter::hit($limiter, 60);
        try {
            $phone = PhoneNumber::fromString($data['to'], WorkspaceLocale::localCallingCode());
        } catch (InvalidArgumentException) {
            throw Problem::unprocessable('invalid-phone', 'That is not a valid phone number. Use the international form: +201012345678.');
        }
        // a new number becomes a contact, as when the customer writes first; a sandbox key writes nothing
        $contactId = $this->contacts->idForPhone($phone->digits)
            ?? ($caller->sandbox ? null : ($this->contacts->resolve([$phone->digits => null])[$phone->digits] ?? null));
        if ($contactId !== null && ($this->contacts->details($contactId)['blocked'] ?? false) === true) {
            throw Problem::conflict('contact-blocked', 'This customer is blocked: nothing automatic is sent to them.');
        }
        $window = $contactId === null ? ['open' => false, 'number_id' => null] : $this->conversations->windowForContact($contactId);
        $numberId = $this->number($data['number_id'] ?? null, $window['number_id']);
        $workspaceId = $caller->workspaceId;

        if ($data['type'] === 'text') {
            if (! $window['open']) {
                throw Problem::conflict('window-closed', 'The customer hasn\'t written in the last 24 hours: send an approved template instead.');
            }
            $category = ($data['purpose'] ?? 'utility') === 'marketing' ? 'marketing' : 'utility';
            $message = new TextMessage(trim($data['text']['body'] ?? ''));
            $cost = 0;
        } else {
            $t = $data['template'] ?? ['name' => '', 'language' => ''];
            $components = $t['components'] ?? (isset($t['params']) && $t['params'] !== []
                ? [['type' => 'body', 'parameters' => array_map(fn (string $p): array => ['type' => 'text', 'text' => $p], $t['params'])]] : []);
            $message = new TemplateMessage($t['name'], $t['language'], $components);
            $approved = $this->templates->approvedTemplate($numberId, $message, ['marketing', 'utility']);
            $category = strtolower($approved->category) === 'marketing' ? 'marketing' : 'utility';
            $cost = $category === 'utility' && $window['open'] ? 0
                : ($this->rates->forCategory($category === 'marketing' ? PricingCategory::Marketing : PricingCategory::Utility, now())[Market::fromPhone($phone->digits)->value] ?? 0);
        }

        $purpose = $category === 'marketing' ? ConsentPurpose::Marketing : ConsentPurpose::Utility;
        // no contact: marketing needs an opt-in; utility is refused to an erased customer who had opted out (their
        // tombstone, owner decision 2026-12-18)
        if ($contactId === null ? ($purpose === ConsentPurpose::Marketing || $this->tombstones->blocks($phone->digits, $purpose)) : ! $this->consents->mayReceive($contactId, $purpose)) {
            throw Problem::conflict('opted-out', "This customer hasn't agreed to {$category} messages.");
        }
        if ($category === 'marketing') {
            $quiet = $this->clock->quietHours();
            $now = CarbonImmutable::now();
            if ($quiet->isQuiet($now)) {
                $at = CarbonImmutable::instance($quiet->nextAllowed($now))->utc();
                throw Problem::make(409, 'quiet-hours', 'Marketing messages wait for the end of quiet hours. Send it again then.', ['retry_at' => $at->toIso8601String()]);
            }
            $blocked = $this->budget->marketingBlocked($workspaceId, $cost);
            if ($blocked !== null) {
                throw Problem::conflict('message-budget-reached', 'The workspace\'s message budget is spent: marketing messages are stopped until next month or a higher budget.');
            }
        }

        $out = [
            'to' => PersonalDataMask::phone($phone->digits), 'contact_id' => $contactId, 'number_id' => $numberId, 'type' => $data['type'],
            'category' => $data['type'] === 'text' ? 'service' : $category, 'estimated_cost_micros' => $cost, 'window_open' => $window['open'],
        ];
        if ($caller->sandbox) {
            return ['id' => null, 'status' => 'sandbox', ...$out];
        }
        $sent = $this->queue($numberId, $phone, $message, $caller->keyId);

        return ['id' => $sent['id'], 'status' => $sent['status'], ...$out];
    }

    /** @return array{id: string, status: string} */
    private function queue(string $numberId, PhoneNumber $to, OutgoingMessage $message, string $keyId): array
    {
        $row = $this->sender->fromNumber($numberId, $to, $message, automatic: true, apiKeyId: $keyId);

        return ['id' => $row->id, 'status' => $row->status->value];
    }

    private function number(?string $chosen, ?string $conversation): string
    {
        if ($chosen !== null) {
            return $this->numbers->isActive($chosen) ? $chosen : throw Problem::unprocessable('number-not-active', 'That WhatsApp number isn\'t connected to this workspace.');
        }
        if ($conversation !== null && $this->numbers->isActive($conversation)) {
            return $conversation;
        }

        return $this->numbers->defaultNumberId() ?? throw Problem::conflict('no-number', 'Connect a WhatsApp number first.');
    }
}
