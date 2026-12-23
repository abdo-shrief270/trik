<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Settings that name a template and its language (confirmation, shipping updates, stock alerts) are checked when they are
 * saved: Meta matches the language exactly, so a template approved only in `ar` never goes out as `ar_EG`, and the seller
 * would find out from messages that didn't arrive. Refused only when Trik knows: the template is approved in another language
 * and not in this one, on every number that may send it. A name nothing is known about, a template still in review and a
 * provider that doesn't answer are accepted as before.
 */
final class TemplateLanguages
{
    /** What saving settings may wait for the providers in all, and how many numbers it asks (with more, it can't tell). */
    private const int BUDGET_SECONDS = 8;

    private const int MAX_NUMBERS = 5;

    public function __construct(private readonly NumberTemplates $templates) {}

    /**
     * Only what the request changes is checked, so settings saved before stay as they are and the rest of the form saves.
     *
     * @param  string|null  $numberId  the settings' own number; null: any active number of the workspace may send
     * @param  array<string, array{0: string|null, 1: string}>  $chosen  request field => [template name, language]
     * @param  array<string, array{0: string|null, 1: string}>  $saved  the same fields as they are saved now
     *
     * @throws Problem 422 template-language-not-approved
     */
    public function check(?string $numberId, array $chosen, array $saved): void
    {
        $changed = array_filter($chosen, fn (array $t, string $field): bool => $t[0] !== null && $t !== ($saved[$field] ?? null), ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        $numbers = WhatsAppNumber::query()->where('status', 'active')->when($numberId !== null, fn ($q) => $q->whereKey($numberId))->orderBy('created_at')->limit(self::MAX_NUMBERS + 1)->get();
        if ($numbers->count() > self::MAX_NUMBERS) {
            return;
        }
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        $wrong = $changed;
        $approved = [];
        foreach ($numbers as $number) {
            $known = $this->templates->approvedLanguages($number, array_values(array_map(fn (array $t): array => [(string) $t[0], $t[1]], $wrong)), $deadline);
            foreach ($wrong as $field => [$name, $language]) {
                $languages = $known[(string) $name] ?? [];
                if ($languages === [] || in_array($language, $languages, true)) {
                    unset($wrong[$field]); // approved here, or nothing is known about it
                } else {
                    $approved[$field] = array_values(array_unique([...($approved[$field] ?? []), ...$languages]));
                }
            }
            if ($wrong === []) {
                return;
            }
        }
        if ($approved === []) {
            return; // no active number to ask
        }

        $errors = [];
        $list = [];
        foreach ($wrong as $field => [$name, $language]) {
            $errors[$field] = ["\"{$name}\" is not approved in \"{$language}\". It is approved in: ".implode(', ', $approved[$field]).'.'];
            $list[] = ['field' => $field, 'name' => $name, 'language' => $language, 'approved_languages' => $approved[$field]];
        }
        throw Problem::unprocessable('template-language-not-approved', array_values($errors)[0][0], ['errors' => $errors, 'templates' => $list]);
    }
}
