<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * A number's message templates as its provider reports them, and the check a template send from a person passes
 * before it is queued: the template exists on the number in that language, it is approved, and its category is
 * allowed there. Without it an unknown or unapproved name was queued and only failed later at Meta (132001).
 *
 * Templates live at the provider (Meta / 360dialog), not in Trik's database. Every listing (the inbox picker, Settings
 * → WhatsApp) asks the provider and keeps the result here for 5 minutes per number, so the send that follows a pick
 * reads the cache and never waits on the provider. A name the cache doesn't show as approved is looked up again, at
 * most once every 30 seconds per number (a template approved a minute ago still goes out; a flood of made-up names
 * can't turn into provider calls). Creating or deleting a template through Trik forgets the number's entry.
 *
 * The cache key is the number's id: callers load the number through the tenant scope first (RLS), so a number of
 * another workspace is never reached.
 */
final class NumberTemplates
{
    public const int TTL_SECONDS = 300;

    public const int RECHECK_AFTER_SECONDS = 30;

    /** Categories the inbox sends: never AUTHENTICATION (one-time codes are a login flow, not a conversation). */
    public const array INBOX_CATEGORIES = ['marketing', 'utility'];

    public function __construct(private readonly ProviderRegistry $providers, private readonly Cache $cache) {}

    /**
     * The provider's list now; refreshes the cache.
     *
     * @return list<Template>
     *
     * @throws ProviderRequestFailed
     */
    public function fresh(WhatsAppNumber $number): array
    {
        $templates = $this->providers->for($number->toConnected())->templates();
        $this->cache->put(self::key($number->id), [
            'at' => now()->getTimestamp(),
            'templates' => array_map(fn (Template $t): array => (array) $t, $templates),
        ], self::TTL_SECONDS);

        return $templates;
    }

    public function forget(string $numberId): void
    {
        $this->cache->forget(self::key($numberId));
    }

    /**
     * Refuses (422) a template the number doesn't have as approved in that language, or whose category isn't in
     * `$categories`. Answers 503 when the provider can't be asked and nothing is cached.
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

        $cached = $this->cached($number->id);
        $template = $cached === null ? null : self::find($cached['templates'], $message);

        if (! self::approved($template) && ($cached === null || now()->getTimestamp() - $cached['at'] >= self::RECHECK_AFTER_SECONDS)) {
            try {
                $template = self::find($this->fresh($number), $message);
            } catch (ProviderRequestFailed) {
                throw new Problem(503, 'templates-unavailable', 'Service Unavailable', 'We couldn\'t check this number\'s templates with WhatsApp. Try again in a moment.', ['retry_after' => 30], ['Retry-After' => '30']);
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
    }

    /** @return array{at: int, templates: list<Template>}|null */
    private function cached(string $numberId): ?array
    {
        $entry = $this->cache->get(self::key($numberId));

        if (! is_array($entry) || ! is_int($entry['at'] ?? null) || ! is_array($entry['templates'] ?? null)) {
            return null;
        }

        $templates = [];
        foreach ($entry['templates'] as $t) {
            if (is_array($t) && is_string($t['name'] ?? null) && is_string($t['language'] ?? null)) {
                $templates[] = new Template(
                    $t['name'],
                    $t['language'],
                    (string) ($t['status'] ?? ''),
                    (string) ($t['category'] ?? ''),
                    array_values(array_filter((array) ($t['components'] ?? []), 'is_array')),
                    isset($t['id']) && is_scalar($t['id']) ? (string) $t['id'] : null,
                );
            }
        }

        return ['at' => $entry['at'], 'templates' => $templates];
    }

    /** @param list<Template> $templates */
    private static function find(array $templates, TemplateMessage $message): ?Template
    {
        foreach ($templates as $t) {
            if ($t->name === $message->name && self::language($t->language) === self::language($message->language)) {
                return $t;
            }
        }

        return null;
    }

    private static function approved(?Template $template): bool
    {
        return $template !== null && strtolower($template->status) === 'approved';
    }

    /** `en_US`, `en-us` and `EN_US` are the same language code. */
    private static function language(string $code): string
    {
        return strtolower(str_replace('-', '_', $code));
    }

    private static function key(string $numberId): string
    {
        return "whatsapp:templates:{$numberId}";
    }
}
