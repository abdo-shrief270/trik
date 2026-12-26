<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * A number's message templates as its provider reports them, and the check a template send from a person passes
 * before it is queued: the template exists on the number in exactly that language code, it is approved, and its
 * category is allowed there. Without it an unknown or unapproved name was queued and only failed later at Meta (132001).
 *
 * Templates live at the provider (Meta / 360dialog), not in Trik's database. Every listing (the inbox picker, Settings
 * → WhatsApp) asks the provider and keeps an index of the result (no components) for 5 minutes per number, so the send
 * that follows a pick reads the cache and never waits on the provider. A name the cache doesn't show as approved is
 * looked up again, at most once every 30 seconds per number (a template approved a minute ago still goes out; a flood
 * of made-up names can't turn into provider calls). Creating or deleting a template through Trik forgets the entries of
 * every number on the same WABA in the workspace (templates belong to the WABA).
 *
 * Time: a send checks under Idempotency's 60 s lock, so its lookup gets SEND_BUDGET_SECONDS in all (paging a large
 * WABA included) and answers 503 when that runs out; a retry with the same key then finds the lock free and the
 * check runs again, rather than the lock expiring under a request that is still running and a retry sending twice.
 * Concurrent sends that need a lookup share one (a lock per number): the others wait for it and read its result.
 * The listing gets LIST_BUDGET_SECONDS (Octane stops a request at 30 s).
 *
 * The cache key is the number's id: callers load the number through the tenant scope first (RLS), so a number of
 * another workspace is never reached.
 */
final class NumberTemplates
{
    public const int TTL_SECONDS = 300;

    public const int RECHECK_AFTER_SECONDS = 30;

    /** The most a send's template lookup takes, waiting for another send's lookup included. */
    public const int SEND_BUDGET_SECONDS = 10;

    /** The most the listing (inbox picker, Settings) waits for the provider. */
    public const int LIST_BUDGET_SECONDS = 20;

    /** How long a provider that didn't answer the setup checklist is not asked again for it (sends and listings still ask). */
    public const int UNANSWERED_SECONDS = 60;

    /** How long the approved ones of the last list are kept for Trik HQ, which never asks by itself. */
    public const int LAST_APPROVED_DAYS = 30;

    private const int MOST_LAST_APPROVED = 200;

    /** Categories the inbox sends: never AUTHENTICATION (one-time codes are a login flow, not a conversation). */
    public const array INBOX_CATEGORIES = ['marketing', 'utility'];

    public function __construct(private readonly ProviderRegistry $providers, private readonly Cache $cache) {}

    /**
     * The provider's list now; refreshes the cache.
     *
     * @param  CarbonInterface|null  $deadline  null: LIST_BUDGET_SECONDS from now
     * @return list<Template>
     *
     * @throws ProviderRequestFailed also when the deadline passes first (retryable)
     */
    public function fresh(WhatsAppNumber $number, ?CarbonInterface $deadline = null): array
    {
        $templates = $this->providers->for($number->toConnected())->templates($deadline ?? now()->addSeconds(self::LIST_BUDGET_SECONDS));
        // only what the send check reads (a WABA can have 6,000 templates; their components stay out of every send)
        $index = array_map(fn (Template $t): array => [$t->name, $t->language, $t->status, $t->category, self::asksToConfirm($t->category, $t->components)], $templates);
        $this->cache->put(self::key($number->id), ['at' => now()->getTimestamp(), 'index' => $index], self::TTL_SECONDS);
        $approved = array_filter($index, static fn (array $t): bool => strtolower($t[2]) === 'approved');
        usort($approved, static fn (array $a, array $b): int => $b[4] <=> $a[4]); // the ones that can ask for a confirmation first
        $this->cache->put(self::key($number->id).':approved', array_map(static fn (array $t): array => [$t[0], $t[4]], array_slice($approved, 0, self::MOST_LAST_APPROVED)), now()->addDays(self::LAST_APPROVED_DAYS));

        return $templates;
    }

    /**
     * The template with its components, from the provider (the cache keeps none): for checks on a draft (a campaign's
     * tracked links, #128), never on a send. Null when the number has no such template.
     *
     * @throws Problem 503 templates-unavailable
     */
    public function withComponents(string $numberId, TemplateMessage $message): ?Template
    {
        try {
            return self::find($this->fresh(WhatsAppNumber::query()->findOrFail($numberId), now()->addSeconds(self::SEND_BUDGET_SECONDS)), $message);
        } catch (ProviderRequestFailed) {
            throw self::unavailable();
        }
    }

    /** Forgets the number's entry and those of the workspace's other numbers on the same WABA (they share templates). */
    public function forget(WhatsAppNumber $number): void
    {
        $ids = $number->waba_id === null ? [$number->id] : WhatsAppNumber::query()->where('waba_id', $number->waba_id)->pluck('id')->push($number->id)->unique();

        foreach ($ids as $id) {
            $this->cache->forget(self::key((string) $id));
            $this->cache->forget(self::key((string) $id).':approved');
        }
    }

    /**
     * Refuses (422) a template the number doesn't have as approved in that language code (exactly as the provider
     * registered it: Meta matches it exactly), or whose category isn't in `$categories`. Answers 503 when the template
     * had to be looked up (the cache doesn't show it as approved) and the provider couldn't answer within
     * SEND_BUDGET_SECONDS.
     *
     * @param  WhatsAppNumber|string  $number  the number or its id (other modules hold only the id)
     * @param  list<string>  $categories  lowercase; null allows every category
     *
     * @throws Problem
     */
    public function ensureSendable(WhatsAppNumber|string $number, TemplateMessage $message, ?array $categories = null): void
    {
        $number = is_string($number) ? WhatsAppNumber::query()->findOrFail($number) : $number;

        // a disconnected number sends nothing anyway (SendMessage answers 409 number-disconnected)
        if ($number->status !== 'active' || ! $this->providers->for($number->toConnected())->supports(Capability::Templates)) {
            return;
        }

        $this->check($number, $message, $categories);
    }

    /**
     * The template as the number has it, approved and in one of `$categories` (campaigns need its category: it
     * decides who may receive it). The same checks and answers as ensureSendable(), and 409 `number-disconnected`
     * for a number that isn't active.
     *
     * @param  WhatsAppNumber|string  $number  the number or its id (other modules hold only the id)
     * @param  list<string>  $categories  lowercase
     *
     * @throws Problem
     */
    public function approvedTemplate(WhatsAppNumber|string $number, TemplateMessage $message, array $categories): Template
    {
        $number = is_string($number) ? WhatsAppNumber::query()->findOrFail($number) : $number;

        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This WhatsApp number is disconnected: connect it again to send.');
        }

        return $this->check($number, $message, $categories);
    }

    /**
     * @param  list<string>|null  $categories
     *
     * @throws Problem
     */
    private function check(WhatsAppNumber $number, TemplateMessage $message, ?array $categories): Template
    {
        $cached = $this->cached($number->id);
        $template = $cached === null ? null : self::find($cached['templates'], $message);

        if (! self::approved($template) && ($cached === null || now()->getTimestamp() - $cached['at'] >= self::RECHECK_AFTER_SECONDS)) {
            try {
                $template = $this->lookUp($number, $message, $cached['at'] ?? null, now()->addSeconds(self::SEND_BUDGET_SECONDS));
            } catch (ProviderRequestFailed) {
                throw self::unavailable();
            }
        }

        if ($template === null || ! self::approved($template)) {
            throw Problem::unprocessable('template-not-approved', "This number has no approved template \"{$message->name}\" in \"{$message->language}\". Refresh the list of templates and pick one.", [
                'template' => ['name' => $message->name, 'language' => $message->language, 'status' => $template === null ? null : strtolower($template->status)],
            ]);
        }

        if ($categories !== null && ! in_array(strtolower($template->category), $categories, true)) {
            throw Problem::unprocessable('template-category-not-allowed', 'Templates in the '.strtolower($template->category).' category can\'t be sent from here.', [
                'template' => ['name' => $message->name, 'language' => $message->language, 'category' => strtolower($template->category)],
                'allowed_categories' => $categories,
            ]);
        }

        return $template;
    }

    /**
     * The languages each of these templates is approved in on the number, from the last list read (the picker's, at most
     * TTL_SECONDS old): never a provider call. A template that isn't approved there, or a number without a recent list, is
     * absent: not known.
     *
     * @param  list<string>  $names
     * @return array<string, list<string>> name => languages
     */
    public function approvedLanguages(string $numberId, array $names): array
    {
        $out = [];
        foreach ($this->cached($numberId)['templates'] ?? [] as $t) {
            if (self::approved($t) && in_array($t->name, $names, true)) {
                $out[$t->name][] = $t->language;
            }
        }

        return $out;
    }

    /**
     * The approved templates that can ask a customer to confirm an order: three quick-reply buttons (Confirm, Change, Cancel)
     * and a category that may be sent. With their words, for a picker and its preview. Kept a minute; null when the
     * provider couldn't answer.
     *
     * @return list<array{name: string, language: string, body: string, buttons: list<string>}>|null
     */
    public function confirmationChoices(string $numberId): ?array
    {
        $key = self::key($numberId).':confirmation';
        $kept = $this->cache->get($key);
        if (is_array($kept)) {
            /** @var list<array{name: string, language: string, body: string, buttons: list<string>}> $kept */
            return $kept;
        }
        try {
            $all = $this->fresh(WhatsAppNumber::query()->findOrFail($numberId), now()->addSeconds(self::SEND_BUDGET_SECONDS));
        } catch (ProviderRequestFailed) {
            return null;
        }
        $choices = [];
        foreach ($all as $t) {
            if (self::approved($t) && self::asksToConfirm($t->category, $t->components)) {
                $body = self::parts($t->components)['body']['text'] ?? null;
                $choices[] = ['name' => $t->name, 'language' => $t->language, 'body' => is_string($body) ? $body : '', 'buttons' => self::quickReplies($t->components)];
            }
        }
        $this->cache->put($key, $choices, 60);

        return $choices;
    }

    /**
     * Whether a template can ask a customer to confirm an order: a category that may be sent, and three quick-reply buttons
     * (Confirm, Change, Cancel). Not the `hello_world` every WhatsApp account starts with.
     *
     * @param  array<mixed>  $components
     */
    public static function asksToConfirm(string $category, array $components): bool
    {
        return in_array(strtolower($category), self::INBOX_CATEGORIES, true) && count(self::quickReplies($components)) === 3;
    }

    /**
     * The number's templates as the last list had them (at most TTL_SECONDS old): never a provider call. Null when there is
     * no recent list, or one kept by a release that didn't note which can ask for a confirmation.
     *
     * @return list<array{name: string, language: string, status: string, asks: bool}>|null
     */
    public function recent(string $numberId): ?array
    {
        $entry = $this->cache->get(self::key($numberId));
        if (! is_array($entry) || ! is_array($entry['index'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($entry['index'] as $t) {
            if (! is_array($t) || ! is_bool($t[4] ?? null)) {
                return null;
            }
            $out[] = ['name' => (string) $t[0], 'language' => (string) $t[1], 'status' => strtolower((string) $t[2]), 'asks' => $t[4]];
        }

        return $out;
    }

    /**
     * recent(), or the provider's list now: for the setup checklist, which is opened often and never fails over it. One lookup per
     * number at a time (a send's too: they share it), and a provider that didn't answer is left alone for UNANSWERED_SECONDS,
     * however often the page is opened. Null: not known.
     *
     * @return list<array{name: string, language: string, status: string, asks: bool}>|null
     */
    public function recentOrAsk(WhatsAppNumber $number, CarbonInterface $deadline): ?array
    {
        $list = $this->recent($number->id);
        if ($list !== null || ! $this->mayAsk($number->id, $deadline)) {
            return $list;
        }
        $store = $this->cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock(self::key($number->id).':refresh', self::SEND_BUDGET_SECONDS + 5) : null;
        try {
            $lock?->block(max(0, (int) floor(now()->diffInSeconds($deadline, false))));
        } catch (LockTimeoutException) {
            return $this->recent($number->id);
        }
        try {
            $list = $this->recent($number->id);
            if ($list !== null || ! $this->mayAsk($number->id, $deadline)) {
                return $list; // whoever had the lock asked
            }
            $this->fresh($number, $deadline);

            return $this->recent($number->id);
        } catch (ProviderRequestFailed) {
            $this->cache->put(self::key($number->id).':unanswered', true, self::UNANSWERED_SECONDS);

            return null;
        } finally {
            $lock?->release();
        }
    }

    /**
     * There is time left, and the provider didn't fail to answer the checklist in the last minute.
     *
     * @phpstan-impure another request may have asked meanwhile
     */
    private function mayAsk(string $numberId, CarbonInterface $deadline): bool
    {
        return now()->lt($deadline) && ! $this->cache->has(self::key($numberId).':unanswered');
    }

    /**
     * The approved templates of the last list anyone in the shop read, up to LAST_APPROVED_DAYS ago: never a provider call.
     *
     * @return list<array{name: string, status: string, asks: bool}>
     */
    public function lastApproved(string $numberId): array
    {
        $kept = $this->cache->get(self::key($numberId).':approved');

        return array_map(static fn (array $t): array => ['name' => (string) $t[0], 'status' => 'approved', 'asks' => (bool) $t[1]], is_array($kept) ? array_values($kept) : []);
    }

    /**
     * @param  array<mixed>  $components
     * @return array<string, array<mixed>> by type, lowercase
     */
    private static function parts(array $components): array
    {
        $parts = [];
        foreach ($components as $c) {
            if (is_array($c)) {
                $parts[strtolower(is_string($c['type'] ?? null) ? $c['type'] : '')] = $c;
            }
        }

        return $parts;
    }

    /**
     * @param  array<mixed>  $components
     * @return list<string>
     */
    private static function quickReplies(array $components): array
    {
        $all = self::parts($components)['buttons']['buttons'] ?? null;
        $buttons = [];
        foreach (is_array($all) ? $all : [] as $b) {
            if (is_array($b) && strtolower((string) ($b['type'] ?? '')) === 'quick_reply') {
                $buttons[] = (string) ($b['text'] ?? '');
            }
        }

        return $buttons;
    }

    public static function unavailable(): Problem
    {
        return new Problem(503, 'templates-unavailable', 'Service Unavailable', 'We couldn\'t check this number\'s templates with WhatsApp. Try again in a moment.', ['retry_after' => 30], ['Retry-After' => '30']);
    }

    /**
     * The template as the provider has it now. One lookup per number at a time: a send that finds another one running
     * waits for it (until the deadline) and reads what it stored, without asking the provider again.
     *
     * @param  int|null  $seenAt  the cache entry's time when this send read it (null: there was none)
     *
     * @throws ProviderRequestFailed
     */
    private function lookUp(WhatsAppNumber $number, TemplateMessage $message, ?int $seenAt, CarbonInterface $deadline): ?Template
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return self::find($this->fresh($number, $deadline), $message);
        }

        $lock = $store->lock(self::key($number->id).':refresh', self::SEND_BUDGET_SECONDS + 5);

        try {
            // whole seconds, rounded down: never waits past the deadline
            $lock->block(max(0, (int) floor(now()->diffInSeconds($deadline, false))));
        } catch (LockTimeoutException) {
            return self::find($this->refreshedSince($number->id, $seenAt) ?? throw new ProviderRequestFailed('Another template lookup is still running.', retryable: true), $message);
        }

        try {
            return self::find($this->refreshedSince($number->id, $seenAt) ?? $this->fresh($number, $deadline), $message);
        } finally {
            $lock->release();
        }
    }

    /**
     * The cached templates if another lookup stored them after this send read the cache, else null.
     *
     * @return list<Template>|null
     */
    private function refreshedSince(string $numberId, ?int $seenAt): ?array
    {
        $cached = $this->cached($numberId);

        return $cached !== null && $cached['at'] !== $seenAt ? $cached['templates'] : null;
    }

    /**
     * The cached index: name, language, status and category of each template (no components).
     *
     * @return array{at: int, templates: list<Template>}|null
     */
    private function cached(string $numberId): ?array
    {
        $entry = $this->cache->get(self::key($numberId));

        if (! is_array($entry) || ! is_int($entry['at'] ?? null) || ! is_array($entry['index'] ?? null)) {
            return null;
        }

        $templates = [];
        foreach ($entry['index'] as $t) {
            [$name, $language, $status, $category] = is_array($t) ? array_pad(array_values($t), 4, null) : [null, null, null, null];
            if (is_string($name) && is_string($language) && is_string($status) && is_string($category)) {
                $templates[] = new Template($name, $language, $status, $category);
            }
        }

        return ['at' => $entry['at'], 'templates' => $templates];
    }

    /** @param list<Template> $templates */
    private static function find(array $templates, TemplateMessage $message): ?Template
    {
        foreach ($templates as $t) {
            if ($t->name === $message->name && $t->language === $message->language) {
                return $t;
            }
        }

        return null;
    }

    private static function approved(?Template $template): bool
    {
        return $template !== null && strtolower($template->status) === 'approved';
    }

    private static function key(string $numberId): string
    {
        return "whatsapp:templates:{$numberId}";
    }
}
