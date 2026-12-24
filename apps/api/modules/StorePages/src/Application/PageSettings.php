<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use App\Support\Commerce\StoreCaller;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Commerce\Application\StorePages\ConnectedStore;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\Confirmation\Application\SettingsWriter;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\Workspaces\Application\AuditLog;

/**
 * The few confirmation settings a store's own page may read and change (drawing SH5); the rest stays in Trik. They are the
 * same settings as Settings › Confirmation, checked and saved by the same SettingsWriter, plus the two switches of what
 * Trik writes back to this store. Two times are said the way a shop thinks of them: `remind_after` (null: no reminder) and
 * `needs_call_after`, from the order to the call (the app counts the last part from the last message).
 */
final class PageSettings
{
    /** The request's field => the setting it is, for errors that come back from the settings' own rules. */
    private const array FIELDS = [
        'enabled' => 'enabled', 'template_name' => 'template', 'template_language' => 'language', 'reminder_after_minutes' => 'remind_after',
        // the app's other templates are sent in the same language: the language is what this page changed
        'reminder_template_name' => 'language', 'address_template_name' => 'language',
        'max_reminders' => 'remind_after', 'escalate_after_minutes' => 'needs_call_after', 'ladder.quiet_hours' => 'quiet_hours', 'ladder' => 'quiet_hours',
    ];

    private const array MINUTES = [15, 30, 60, 120, 240, 720, 1440];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SettingsWriter $confirmation,
        private readonly ConnectedStores $stores,
        private readonly NumberDirectory $numbers,
        private readonly NumberTemplates $templates,
        private readonly AuditLog $audit,
    ) {}

    /** @return array<string, mixed> the shape of a change; what the values may be is SettingsWriter's */
    public static function rules(): array
    {
        return [
            'expected_revision' => ['required', 'string', 'max:64'],
            'enabled' => ['sometimes', 'boolean:strict'],
            'template' => ['sometimes', 'string', 'max:512'],
            'language' => ['sometimes', 'string', 'max:16'],
            'remind_after' => ['sometimes', 'nullable', 'integer:strict'],
            'needs_call_after' => ['sometimes', 'integer:strict'],
            'quiet_hours' => ['sometimes', 'nullable', 'array:from,to'],
            'quiet_hours.from' => ['required_with:quiet_hours', 'string', 'date_format:H:i'],
            'quiet_hours.to' => ['required_with:quiet_hours', 'string', 'date_format:H:i', 'different:quiet_hours.from'],
            'tag_when_confirmed' => ['sometimes', 'boolean:strict'],
            'cancel_in_store' => ['sometimes', 'boolean:strict'],
        ];
    }

    /** @return array<string, mixed> */
    public function show(ConnectedStore $store): array
    {
        $settings = $this->confirmation->current();
        $numberId = $this->numberId($settings);
        $choices = $numberId === null ? [] : $this->templates->confirmationChoices($numberId);
        $values = $this->values($store, $settings);

        return [
            'revision' => self::hash($values),
            ...$values,
            'options' => [
                // null: WhatsApp couldn't be asked just now
                'templates' => $choices === null ? null : array_map(fn (array $t): array => [...$t, 'label' => Words::template($t['name'], $t['language'])], $choices),
                'remind_after' => self::with($values['remind_after']),
                'needs_call_after' => self::with($values['needs_call_after']),
                // reminders keep to the quiet hours only where Reminders and quiet hours is on
                'quiet_hours' => Features::enabled('confirmation_ladder', $this->tenant->require()),
            ],
        ];
    }

    /** @param  array<string, mixed>|null  $settings */
    public function revision(ConnectedStore $store, ?array $settings = null): string
    {
        return self::hash($this->values($store, $settings ?? $this->confirmation->current()));
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     * @return array<string, mixed> as show()
     *
     * @throws Problem 409 settings-changed (with `current`), 422
     */
    public function save(ConnectedStore $store, array $data, StoreCaller $caller): array
    {
        $tags = $this->storeSettings($store, $data);
        // WhatsApp is asked before the settings are locked: a slow answer holds nobody else's save. A change that is too late
        // asks nothing: it is refused below
        $seen = $this->confirmation->current();
        $choices = hash_equals($this->revision($store, $seen), (string) $data['expected_revision']) && self::choosesTemplate($data, $seen) ? $this->choices($seen) : null;
        [$changed, $now] = $this->confirmation->exclusively(function () use ($store, $data, $tags, $choices): array {
            $fresh = $this->stores->find($store->id) ?? $store;
            $before = $this->confirmation->current();
            $was = $this->values($fresh, $before);
            if (! hash_equals(self::hash($was), (string) $data['expected_revision']) || ($choices === null && self::choosesTemplate($data, $before))) {
                return [null, $fresh];
            }
            $change = $this->change($data, $before);
            if ($choices !== null) {
                self::checkTemplate((string) ($data['template'] ?? $before['template_name']), (string) ($data['language'] ?? $before['template_language']), $choices);
            }
            if ($change !== []) {
                $change = $this->checked($change);
                try {
                    $this->confirmation->save($change);
                } catch (Problem $e) {
                    throw self::renamed($e);
                }
            }
            if ($tags !== []) {
                $this->stores->updateSettings($store->id, $tags);
            }
            $fresh = $this->stores->find($store->id) ?? $store;

            return [array_keys(array_filter($this->values($fresh, $this->confirmation->current()), fn (mixed $v, string $k): bool => $v !== $was[$k], ARRAY_FILTER_USE_BOTH)), $fresh];
        });
        if ($changed === null) {
            throw Problem::make(409, 'settings-changed', 'Someone changed these settings after you opened them. Look at them again before you save.', ['current' => $this->show($now)]);
        }
        if ($changed !== []) {
            $this->audit->workspace($caller->workspaceId, 'commerce.page_settings_changed', null, null, [...StoreWrites::who($caller), 'changed' => $changed]);
        }

        return $this->show($now);
    }

    /** @param  array<string, mixed>  $settings  the confirmation settings */
    public static function needsCallAfter(array $settings): int
    {
        return (int) $settings['reminder_after_minutes'] * (int) $settings['max_reminders'] + (int) $settings['escalate_after_minutes'];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{enabled: bool, template: string|null, language: string, remind_after: int|null, needs_call_after: int, quiet_hours: array{from: string, to: string}|null, tag_when_confirmed: bool|null, cancel_in_store: bool|null}
     */
    private function values(ConnectedStore $store, array $settings): array
    {
        $quiet = $settings['ladder']['quiet_hours'] ?? null;
        $hours = is_string($quiet) && str_contains($quiet, '-') ? explode('-', $quiet, 2) : null;

        return [
            'enabled' => (bool) $settings['enabled'],
            'template' => $settings['template_name'],
            'language' => (string) $settings['template_language'],
            'remind_after' => (int) $settings['max_reminders'] === 0 ? null : (int) $settings['reminder_after_minutes'],
            'needs_call_after' => self::needsCallAfter($settings),
            'quiet_hours' => $hours === null ? null : ['from' => $hours[0], 'to' => $hours[1]],
            // null: this platform has no such switch
            'tag_when_confirmed' => $store->tagSetting === null ? null : ($store->settings[$store->tagSetting] ?? false),
            'cancel_in_store' => $store->cancelSetting === null ? null : ($store->settings[$store->cancelSetting] ?? false),
        ];
    }

    /**
     * The change in the settings' own fields.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    private function change(array $data, array $before): array
    {
        $change = [];
        foreach (['enabled' => 'enabled', 'template' => 'template_name', 'language' => 'template_language'] as $field => $setting) {
            if (array_key_exists($field, $data)) {
                $change[$setting] = $data[$field];
            }
        }
        if (array_key_exists('quiet_hours', $data)) {
            $change['ladder'] = ['quiet_hours' => $data['quiet_hours'] === null ? null : $data['quiet_hours']['from'].'-'.$data['quiet_hours']['to']];
        }
        if (array_key_exists('remind_after', $data) || array_key_exists('needs_call_after', $data)) {
            $after = array_key_exists('remind_after', $data) ? $data['remind_after'] : ((int) $before['max_reminders'] === 0 ? null : (int) $before['reminder_after_minutes']);
            $reminders = $after === null ? 0 : max(1, (int) $before['max_reminders']);
            $change['max_reminders'] = $reminders;
            if ($after !== null) {
                $change['reminder_after_minutes'] = $after;
            }
            $change['escalate_after_minutes'] = (int) ($data['needs_call_after'] ?? self::needsCallAfter($before)) - (int) $after * $reminders;
            if ($change['escalate_after_minutes'] < 5) {
                throw Problem::invalid(['needs_call_after' => ['An order moves to "Needs a call" after its reminder: choose a longer time than the reminder\'s.']]);
            }
        }

        return $change;
    }

    /**
     * The same rules as the app's page, with the errors under this page's names.
     *
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function checked(array $change): array
    {
        try {
            return Validator::make($change, SettingsWriter::rules())->validate();
        } catch (ValidationException $e) {
            throw self::renamed(Problem::invalid($e->errors()));
        }
    }

    /** An error of the settings' own rules, with its fields under this page's names. */
    private static function renamed(Problem $e): Problem
    {
        if (! is_array($e->extra['errors'] ?? null)) {
            return $e;
        }
        $errors = [];
        foreach ($e->extra['errors'] as $field => $messages) {
            $errors[self::FIELDS[$field] ?? $field] ??= array_values((array) $messages);
        }

        return new Problem($e->status, $e->problemCode, $e->title, $e->detail, [...$e->extra, 'errors' => $errors], $e->headers);
    }

    /**
     * Does this change what is sent: another template, or the same one in another language?
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $settings
     */
    private static function choosesTemplate(array $data, array $settings): bool
    {
        $name = $data['template'] ?? $settings['template_name'];

        return $name !== null && [$name, $data['language'] ?? $settings['template_language']] !== [$settings['template_name'], $settings['template_language']];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<array{name: string, language: string, body: string, buttons: list<string>}>
     */
    private function choices(array $settings): array
    {
        $numberId = $this->numberId($settings) ?? throw Problem::conflict('whatsapp-not-connected', 'Connect a WhatsApp number in Trik first.');

        return $this->templates->confirmationChoices($numberId) ?? throw NumberTemplates::unavailable();
    }

    /**
     * Only a template Meta approved for a confirmation, in that language, from the list the page showed.
     *
     * @param  list<array{name: string, language: string, body: string, buttons: list<string>}>  $choices
     */
    private static function checkTemplate(string $name, string $language, array $choices): void
    {
        $languages = array_column(array_filter($choices, fn (array $t): bool => $t['name'] === $name), 'language');
        if ($languages === []) {
            throw Problem::invalid(['template' => ['Choose one of the approved templates.']]);
        }
        if (! in_array($language, $languages, true)) {
            throw Problem::invalid(['language' => ['This template is approved in: '.implode(', ', $languages).'.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, bool>
     */
    private function storeSettings(ConnectedStore $store, array $data): array
    {
        $out = [];
        foreach (['tag_when_confirmed' => $store->tagSetting, 'cancel_in_store' => $store->cancelSetting] as $field => $setting) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            if ($setting === null) {
                throw Problem::invalid([$field => ['This store has no such setting.']]);
            }
            $out[$setting] = (bool) $data[$field];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $settings */
    private function numberId(array $settings): ?string
    {
        $chosen = $settings['number_id'] ?? null;

        return is_string($chosen) && $this->numbers->isActive($chosen) ? $chosen : $this->numbers->defaultNumberId();
    }

    /** @param  array<string, mixed>  $values */
    private static function hash(array $values): string
    {
        return substr(hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)), 0, 24);
    }

    /** @return list<int> */
    private static function with(?int $current): array
    {
        $all = $current === null || in_array($current, self::MINUTES, true) ? self::MINUTES : [...self::MINUTES, $current];
        sort($all);

        return $all;
    }
}
