<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Modules\Automations\Domain\Placeholders;
use Modules\Campaigns\Application\CampaignClock;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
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
use Modules\WhatsApp\Domain\Template;

/**
 * An automation's messages (#248), with the rules every automatic message follows:
 *  - free-form text only inside the 24-hour window (#60): outside it the step is skipped (`window-closed`); a template
 *    goes inside or outside;
 *  - consent (#76, #127): utility to customers who didn't opt out, marketing only to those who opted in (`opted-out`);
 *    a template's purpose is its category as WhatsApp has it, a text's the automation's `settings.purpose`;
 *  - marketing waits for the end of quiet hours (#126, the workspace's time zone): the run sleeps and tries again;
 *  - marketing templates stop at the budget's hard stop (#136/#560): skipped `message-budget-reached`;
 *  - a blocked customer (#72) gets nothing (WhatsApp's SendMessage refuses automatic messages to them too);
 *  - every message is automatic (it doesn't answer the customer for the response clock) and carries its estimated cost:
 *    a text in the window is a free service message; a utility template in the window is free; otherwise the rate of
 *    its category for the customer's market (MessageCosts' rate card).
 * Sent inside the step's transaction: the step's row and the queued message commit together (sent once).
 */
final class Messaging
{
    /** @var array<string, Template|Problem> a template step's approval looked up before its transaction */
    private array $prefetched = [];

    public function __construct(
        private readonly SendMessage $sender,
        private readonly NumberTemplates $templates,
        private readonly NumberDirectory $numbers,
        private readonly ContactConsents $consents,
        private readonly BudgetGate $budget,
        private readonly CampaignClock $clock,
        private readonly RateCatalog $rates,
    ) {}

    /** @param array<string, mixed> $step */
    public function text(array $step, string $purpose, RunFacts $facts, string $workspaceId): StepOutcome
    {
        return $this->send($this->planText($step, $purpose, $facts));
    }

    /** @param array<string, mixed> $step */
    public function template(array $step, RunFacts $facts, string $workspaceId): StepOutcome
    {
        return $this->send($this->planTemplate($step, $facts, $workspaceId));
    }

    /**
     * What a text step would send now, or why it wouldn't (the test run shows this without sending).
     *
     * @param  array<string, mixed>  $step
     * @return StepOutcome|array{number_id: string, phone: string, message: OutgoingMessage, outcome: array<string, mixed>, cost: int}
     */
    public function planText(array $step, string $purpose, RunFacts $facts): StepOutcome|array
    {
        $contact = $facts->contact();
        if ($contact === null) {
            return StepOutcome::skipped('no-contact');
        }
        if ($contact['blocked']) {
            return StepOutcome::skipped('contact-blocked');
        }
        $window = $facts->window();
        if (! $window['open']) {
            return StepOutcome::skipped('window-closed');
        }
        $consent = $purpose === 'marketing' ? ConsentPurpose::Marketing : ConsentPurpose::Utility;
        if (! $this->consents->mayReceive($facts->contactId, $consent)) {
            return StepOutcome::skipped('opted-out', ['purpose' => $purpose]);
        }
        if ($purpose === 'marketing' && ($until = $this->quietUntil()) !== null) {
            return StepOutcome::defer($until, 'quiet-hours');
        }
        $texts = is_array($step['text'] ?? null) ? $step['text'] : [];
        $language = $facts->language();
        $raw = null;
        foreach ([$language, $language === 'ar' ? 'en' : 'ar'] as $lang) {
            if (is_string($texts[$lang] ?? null) && trim($texts[$lang]) !== '') {
                $raw = $texts[$lang];
                break;
            }
        }
        $text = $raw === null ? '' : trim($this->fill($raw, $facts));
        if ($text === '') {
            return StepOutcome::skipped('empty-text');
        }
        $numberId = $this->number($step, $window['number_id']);
        if ($numberId === null) {
            return StepOutcome::failed('no-number');
        }

        return ['number_id' => $numberId, 'phone' => $contact['phone'], 'message' => new TextMessage($text), 'cost' => 0,
            'outcome' => ['number_id' => $numberId, 'language' => $language, 'category' => 'service', 'text' => $text]];
    }

    /**
     * What a template step would send now, or why it wouldn't.
     *
     * @param  array<string, mixed>  $step
     * @return StepOutcome|array{number_id: string, phone: string, message: OutgoingMessage, outcome: array<string, mixed>, cost: int}
     */
    public function planTemplate(array $step, RunFacts $facts, string $workspaceId): StepOutcome|array
    {
        $contact = $facts->contact();
        if ($contact === null) {
            return StepOutcome::skipped('no-contact');
        }
        if ($contact['blocked']) {
            return StepOutcome::skipped('contact-blocked');
        }
        $numberId = $this->number($step, $facts->window()['number_id']);
        if ($numberId === null) {
            return StepOutcome::failed('no-number');
        }
        $template = is_array($step['template'] ?? null) ? $step['template'] : [];
        $params = [];
        $missing = [];
        foreach (is_array($template['params'] ?? null) ? $template['params'] : [] as $p) {
            $value = trim(Placeholders::fill(is_string($p) ? $p : '', $facts->variables(self::names(is_string($p) ? $p : '')), $missing));
            $params[] = ['type' => 'text', 'text' => self::clean($value)];
        }
        if ($missing !== [] || in_array('', array_column($params, 'text'), true)) {
            return StepOutcome::failed('missing-variable', ['variables' => array_values(array_unique($missing))]);
        }
        $message = new TemplateMessage((string) ($template['name'] ?? ''), (string) ($template['language'] ?? ''), $params === [] ? [] : [['type' => 'body', 'parameters' => $params]]);

        try {
            $approved = $this->approved($numberId, $message);
        } catch (Problem $e) {
            if ($e->status >= 500) {
                throw $e; // the provider is down: the job is retried
            }

            return StepOutcome::failed($e->problemCode, ['template' => $message->name, 'language' => $message->language]);
        }
        $category = strtolower($approved->category) === 'marketing' ? 'marketing' : 'utility';
        if (! $this->consents->mayReceive($facts->contactId, $category === 'marketing' ? ConsentPurpose::Marketing : ConsentPurpose::Utility)) {
            return StepOutcome::skipped('opted-out', ['purpose' => $category]);
        }
        $cost = $category === 'utility' && $facts->window()['open'] ? 0
            : ($this->rates->forCategory($category === 'marketing' ? PricingCategory::Marketing : PricingCategory::Utility, now())[Market::fromPhone($contact['phone'])->value] ?? 0);
        if ($category === 'marketing') {
            if (($until = $this->quietUntil()) !== null) {
                return StepOutcome::defer($until, 'quiet-hours');
            }
            $blocked = $this->budget->marketingBlocked($workspaceId, $cost);
            if ($blocked !== null) {
                return StepOutcome::skipped('message-budget-reached', ['scope' => $blocked['scope']]);
            }
        }

        return ['number_id' => $numberId, 'phone' => $contact['phone'], 'message' => $message, 'cost' => $cost,
            'outcome' => ['number_id' => $numberId, 'template' => $message->name, 'language' => $message->language, 'category' => $category,
                'params' => array_column($params, 'text')]];
    }

    /**
     * A template step's approval, looked up before the step's transaction (RunEngine): the provider may be asked when
     * the number's cached list lacks it, which must never happen while the run's row is locked. The answer (or the
     * refusal) is kept for that number and template only, and used once.
     *
     * @param  array<string, mixed>  $step
     */
    public function prefetchTemplate(array $step, RunFacts $facts): void
    {
        $this->prefetched = [];
        $contact = $facts->contact();
        if ($contact === null || $contact['blocked']) {
            return;
        }
        $numberId = $this->number($step, $facts->window()['number_id']);
        $template = is_array($step['template'] ?? null) ? $step['template'] : [];
        if ($numberId === null) {
            return;
        }
        $message = new TemplateMessage((string) ($template['name'] ?? ''), (string) ($template['language'] ?? ''), []);
        $key = self::templateKey($numberId, $message);
        try {
            $this->prefetched[$key] = $this->templates->approvedTemplate($numberId, $message, ['marketing', 'utility']);
        } catch (Problem $e) {
            $this->prefetched[$key] = $e;
        }
    }

    public function forgetPrefetched(): void
    {
        $this->prefetched = [];
    }

    /** @throws Problem */
    private function approved(string $numberId, TemplateMessage $message): Template
    {
        $key = self::templateKey($numberId, $message);
        $found = $this->prefetched[$key] ?? null;
        unset($this->prefetched[$key]);
        if ($found instanceof Problem) {
            throw $found;
        }

        return $found ?? $this->templates->approvedTemplate($numberId, $message, ['marketing', 'utility']);
    }

    private static function templateKey(string $numberId, TemplateMessage $message): string
    {
        return $numberId."\n".$message->name."\n".$message->language;
    }

    /** @param StepOutcome|array{number_id: string, phone: string, message: OutgoingMessage, outcome: array<string, mixed>, cost: int} $plan */
    private function send(StepOutcome|array $plan): StepOutcome
    {
        if ($plan instanceof StepOutcome) {
            return $plan;
        }
        try {
            $sent = $this->sender->fromNumber($plan['number_id'], PhoneNumber::fromString($plan['phone']), $plan['message'], automatic: true);
        } catch (Problem $e) {
            return StepOutcome::failed($e->problemCode);
        }
        $outcome = $plan['outcome'];
        unset($outcome['text'], $outcome['params']); // the message itself is in the conversation, not copied here

        return new StepOutcome('done', outcome: $outcome, costMicros: $plan['cost'], messageId: $sent->id);
    }

    /** A text with its {{variables}} filled (a missing one becomes empty). */
    public function fill(string $text, RunFacts $facts): string
    {
        return Placeholders::fill($text, $facts->variables(self::names($text)));
    }

    /** @return list<string> */
    public static function names(string $text): array
    {
        preg_match_all('/\{\{\s*([a-z_.]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }

    /** Marketing waits for the end of quiet hours: when they end, or null when it isn't quiet now. */
    private function quietUntil(): ?CarbonImmutable
    {
        $quiet = $this->clock->quietHours();
        $now = CarbonImmutable::now();

        return $quiet->isQuiet($now) ? CarbonImmutable::instance($quiet->nextAllowed($now))->utc() : null;
    }

    /** @param array<string, mixed> $step */
    private function number(array $step, ?string $conversationNumber): ?string
    {
        $chosen = is_string($step['number_id'] ?? null) ? $step['number_id'] : null;
        foreach ([$chosen, $conversationNumber] as $id) {
            if ($id !== null && $this->numbers->isActive($id)) {
                return $id;
            }
        }

        return $chosen === null ? $this->numbers->defaultNumberId() : null;
    }

    /** Template values Trik fills: no new lines or tabs, at most 4 spaces in a row (Meta's 132018). */
    private static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\r\n\t]+/', ' ', $value);

        return mb_substr((string) preg_replace('/ {5,}/', '    ', $value), 0, 1024);
    }
}
