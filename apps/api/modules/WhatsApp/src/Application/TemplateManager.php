<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Events\EventPublisher;
use App\Support\Http\Problem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Events\TemplatesApproved;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\TemplateLibrary;
use Modules\WhatsApp\Domain\TemplateReview;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\AuditLog;

/**
 * The template manager (#52) and library (#53), in the active workspace. A template is made per number and language
 * (header, body with variables and examples, footer, buttons; TemplateReview builds Meta's components and checks them),
 * kept as a draft until it is submitted to the number's provider, then tracked: Meta's `message_template_status_update`
 * webhooks move it (pending → approved, rejected with a reason and a suggested fix, paused, disabled…). A rejected,
 * paused or approved template can be edited and submitted again where the provider edits templates in place
 * (Capability::TemplateEdits; 360dialog doesn't: submit it under a new name). Deleting a submitted template deletes it
 * at the provider too: Meta deletes every language of that name, so Trik drops them all.
 *
 * Templates on the test number (#268) are approved at once by the Lab provider.
 */
final class TemplateManager
{
    public const array EDITABLE = ['draft', 'rejected', 'paused', 'approved', 'disabled'];

    public function __construct(private readonly ProviderRegistry $providers, private readonly NumberTemplates $cache, private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $data  validated: number_id, name, language, category, header, body, examples, footer, buttons, submit
     */
    public function create(array $data, string $userId, ?string $libraryKey = null): ManagedTemplate
    {
        $number = $this->number((string) $data['number_id']);
        $components = self::componentsFrom($data);
        $category = strtolower((string) $data['category']);
        $this->refuseIfInvalid($components, $category, (bool) ($data['submit'] ?? false));

        try {
            $template = DB::transaction(fn (): ManagedTemplate => ManagedTemplate::query()->create([
                'number_id' => $number->id,
                'name' => (string) $data['name'],
                'language' => (string) $data['language'],
                'category' => $category,
                'status' => 'draft',
                'components' => $components,
                'library_key' => $libraryKey,
                'created_by' => $userId,
                'status_changed_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('template-exists', 'This number already has a template with this name and language.');
        }

        return ($data['submit'] ?? false) ? $this->submit($template, $userId) : $template;
    }

    /**
     * A library template copied as a draft (#53), optionally under another name or on another language code.
     *
     * @param  array<string, mixed>  $data  validated: number_id, name?
     */
    public function useLibrary(string $key, array $data, string $userId): ManagedTemplate
    {
        $entry = TemplateLibrary::find($key) ?? throw Problem::notFound('library-template-not-found', 'No such template in the library.');
        $buttons = array_map(fn (string $text): array => ['type' => 'quick_reply', 'text' => $text], $entry['buttons']);

        return $this->create([
            'number_id' => $data['number_id'],
            'name' => $data['name'] ?? $entry['name'],
            'language' => $entry['language'],
            'category' => $entry['category'],
            'header' => null,
            'body' => $entry['body'],
            'examples' => $entry['examples'],
            'footer' => $entry['footer'],
            'buttons' => $buttons,
            'submit' => (bool) ($data['submit'] ?? false),
        ], $userId, $key);
    }

    /** @param array<string, mixed> $data validated; only the fields sent change */
    public function update(ManagedTemplate $template, array $data, string $userId): ManagedTemplate
    {
        if (! in_array($template->status, self::EDITABLE, true)) {
            throw self::notEditable($template);
        }
        if ($template->status !== 'draft' && (isset($data['name']) || isset($data['language']))) {
            throw Problem::make(409, 'template-not-editable', 'A submitted template keeps its name and language: make a new template instead.', ['status' => $template->status]);
        }

        $fields = TemplateReview::fields($template->components);
        $merged = [
            'header' => array_key_exists('header', $data) ? $data['header'] : $fields['header'],
            'body' => $data['body'] ?? $fields['body'],
            'examples' => $data['examples'] ?? $fields['examples'],
            'footer' => array_key_exists('footer', $data) ? $data['footer'] : $fields['footer'],
            'buttons' => $data['buttons'] ?? $fields['buttons'],
        ];
        $components = self::componentsFrom($merged);
        $category = strtolower((string) ($data['category'] ?? $template->category));
        $this->refuseIfInvalid($components, $category, (bool) ($data['submit'] ?? false));

        $template->forceFill(array_filter([
            'name' => $data['name'] ?? null,
            'language' => $data['language'] ?? null,
            'category' => $category,
            'components' => $components,
        ], fn (mixed $v): bool => $v !== null));
        try {
            $template->save();
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('template-exists', 'This number already has a template with this name and language.');
        }

        return ($data['submit'] ?? false) ? $this->submit($template, $userId) : $template;
    }

    /** Sends the template for review: a draft is created at the provider, a submitted one is edited in place. */
    public function submit(ManagedTemplate $template, string $userId): ManagedTemplate
    {
        if (! in_array($template->status, self::EDITABLE, true)) {
            throw self::notEditable($template);
        }
        $this->refuseIfInvalid($template->components, $template->category, true);
        $number = $this->number($template->number_id);
        $adapter = $this->adapter($number);

        try {
            if ($template->provider_template_id === null) {
                $id = $adapter->createTemplate($template->name, $template->language, strtoupper($template->category), $template->components);
                $template->provider_template_id = $id;
            } else {
                if (! $adapter->supports(Capability::TemplateEdits)) {
                    throw Problem::unprocessable('template-edit-unsupported', 'This number\'s provider can\'t change a submitted template. Save it under a new name and submit that.');
                }
                $adapter->editTemplate($template->provider_template_id, strtoupper($template->category), $template->components);
            }
        } catch (UnsupportedCapability) {
            throw Problem::unprocessable('template-edit-unsupported', 'This number\'s provider can\'t change a submitted template. Save it under a new name and submit that.');
        } catch (ProviderRequestFailed $e) {
            throw $e->retryable ? NumberTemplates::unavailable() : Problem::unprocessable('template-refused', 'WhatsApp refused the template: '.$e->getMessage(), ['provider_error' => $e->toArray()]);
        }

        // the Lab provider (test number, System Lab) approves at once; the real ones review it
        $status = $number->provider === Provider::Lab ? 'approved' : 'pending';
        $template->forceFill(['status' => $status, 'rejection_reason' => null, 'submitted_at' => now(), 'status_changed_at' => now()])->save();
        $this->cache->forget($number);
        $this->audit->workspace($number->workspace_id, 'whatsapp.template_submitted', $userId, null, ['template_id' => $template->id, 'name' => $template->name, 'language' => $template->language]);

        return $template;
    }

    private static function notEditable(ManagedTemplate $template): Problem
    {
        return Problem::make(409, 'template-not-editable', $template->status === 'flagged'
            ? 'Customers reported this template, so WhatsApp takes no change of it now: make a new template instead.'
            : 'WhatsApp is reviewing this template: wait for its decision before you change it.', ['status' => $template->status]);
    }

    /** Deletes the template, at the provider too once submitted (every language of the name, as Meta does). */
    public function delete(ManagedTemplate $template, string $userId): void
    {
        // a draft goes whatever its number's state; a submitted template is deleted at the provider first
        $number = $template->provider_template_id !== null ? $this->number($template->number_id) : WhatsAppNumber::query()->findOrFail($template->number_id);
        if ($template->provider_template_id !== null) {
            try {
                $this->adapter($number)->deleteTemplate($template->name);
            } catch (ProviderRequestFailed $e) {
                // already gone there is fine; anything else is the provider's answer
                if ($e->httpStatus !== 404) {
                    throw $e->retryable ? NumberTemplates::unavailable() : Problem::unprocessable('template-refused', 'WhatsApp refused to delete the template: '.$e->getMessage(), ['provider_error' => $e->toArray()]);
                }
            }
            ManagedTemplate::query()->where('number_id', $number->id)->where('name', $template->name)->whereNotNull('provider_template_id')->delete();
            $this->cache->forget($number);
        }
        $template->delete();
        $this->audit->workspace($number->workspace_id, 'whatsapp.template_deleted', $userId, null, ['template_id' => $template->id, 'name' => $template->name, 'language' => $template->language]);
    }

    /**
     * A template status webhook for the WABA of $numberId (#52): every template of that WABA's numbers in this workspace
     * with that provider id, or with that name and language. A number without a WABA id matches only itself. Returns
     * how many changed.
     */
    public function applyStatus(string $numberId, TemplateStatusUpdate $update): int
    {
        $status = $update->status();
        $number = WhatsAppNumber::query()->find($numberId);
        if ($status === null || $number === null) {
            return 0;
        }
        // the WABA's numbers: only with a WABA to match. `where('waba_id', null)` would be `waba_id is null` and take in
        // every number of the provider that has no WABA (another account's templates of the same name would change)
        $numbers = $number->waba_id === null || $number->waba_id === ''
            ? [$numberId]
            : (WhatsAppNumber::query()->where('provider', $number->provider)->where('waba_id', $number->waba_id)->pluck('id')->all() ?: [$numberId]);

        /** @var \Closure(): Builder<ManagedTemplate> $matching */
        $matching = fn (): Builder => ManagedTemplate::query()->whereIn('number_id', $numbers)
            ->where(function ($q) use ($update): void {
                $q->when($update->templateId !== null, fn ($q) => $q->where('provider_template_id', $update->templateId))
                    ->orWhere(fn ($q) => $q->where('name', $update->name)->when($update->language !== null, fn ($q) => $q->where('language', $update->language)));
            });
        // newly approved ones, for whoever made them (a repeated webhook, or one coming back from a pause, is no news)
        $approved = $status !== 'approved' ? [] : array_values($matching()->whereIn('status', ['pending', 'rejected', 'in_appeal'])->get(['id', 'name', 'language', 'created_by'])
            ->map(fn (ManagedTemplate $t): array => ['id' => $t->id, 'name' => $t->name, 'language' => $t->language, 'created_by' => $t->created_by])->all());

        $changed = $matching()
            ->update([
                'status' => $status,
                'rejection_reason' => $status === 'rejected' ? mb_substr((string) ($update->reason ?? 'NONE'), 0, 255) : null,
                'status_changed_at' => now(),
                'updated_at' => now(),
            ]);

        foreach (WhatsAppNumber::query()->whereIn('id', $numbers)->get() as $n) {
            $this->cache->forget($n);
        }
        if ($approved !== []) {
            $event = new TemplatesApproved($number->workspace_id, $approved);
            DB::afterCommit(fn () => app(EventPublisher::class)->publish($event));
        }

        return $changed;
    }

    /**
     * Also records a template created through the provider-level endpoint (POST /whatsapp/numbers/{number}/templates), so
     * its status is tracked here too.
     *
     * @param  list<array<string, mixed>>  $components
     */
    public function track(WhatsAppNumber $number, string $name, string $language, string $category, array $components, string $providerId, string $userId): void
    {
        ManagedTemplate::query()->upsert([[
            'id' => (string) Str::uuid7(),
            'workspace_id' => $number->workspace_id,
            'number_id' => $number->id,
            'name' => $name,
            'language' => $language,
            'category' => strtolower($category),
            'status' => $number->provider === Provider::Lab ? 'approved' : 'pending',
            'components' => json_encode($components, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'provider_template_id' => $providerId,
            'created_by' => $userId,
            'submitted_at' => now(),
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['number_id', 'name', 'language'], ['category', 'status', 'components', 'provider_template_id', 'submitted_at', 'status_changed_at', 'updated_at']);
    }

    /** @return array<string, mixed> */
    public function present(ManagedTemplate $t, ?WhatsAppNumber $number = null): array
    {
        $fields = TemplateReview::fields($t->components);
        $review = TemplateReview::check($t->components, $t->category);

        return [
            'id' => $t->id,
            'number_id' => $t->number_id,
            'test_number' => $number !== null && $number->is_test,
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'status' => $t->status,
            ...$fields,
            'components' => $t->components,
            'provider_template_id' => $t->provider_template_id,
            'library_key' => $t->library_key,
            'rejection' => $t->status === 'rejected' ? ['reason' => $t->rejection_reason, 'suggestion' => TemplateReview::suggestion($t->rejection_reason)] : null,
            'problems' => $review,
            'submitted_at' => $t->submitted_at?->toIso8601String(),
            'status_changed_at' => $t->status_changed_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function componentsFrom(array $data): array
    {
        /** @var array{format: string, text?: string|null, example?: string|null}|null $header */
        $header = is_array($data['header'] ?? null) ? $data['header'] : null;
        /** @var list<array{type: string, text: string, url?: string|null, phone_number?: string|null, example?: string|null}> $buttons */
        $buttons = array_values(array_filter((array) ($data['buttons'] ?? []), 'is_array'));

        return TemplateReview::components(
            $header,
            (string) ($data['body'] ?? ''),
            array_values(array_map('strval', (array) ($data['examples'] ?? []))),
            isset($data['footer']) ? (string) $data['footer'] : null,
            $buttons,
        );
    }

    /** @param list<array<string, mixed>> $components */
    private function refuseIfInvalid(array $components, string $category, bool $submitting): void
    {
        $review = TemplateReview::check($components, $category);
        // a draft may be unfinished, but never beyond what the fields hold
        $hard = $submitting ? $review['errors'] : array_values(array_filter($review['errors'], fn (array $e): bool => in_array($e['code'], ['body-too-long', 'too-many-buttons', 'header-format-invalid'], true)));
        if ($hard !== []) {
            throw Problem::unprocessable('template-invalid', 'WhatsApp would reject this template: '.implode(', ', array_unique(array_column($hard, 'code'))).'.', ['problems' => $hard, 'warnings' => $review['warnings']]);
        }
    }

    private function number(string $id): WhatsAppNumber
    {
        $number = WhatsAppNumber::query()->find($id) ?? throw Problem::notFound('number-not-found', 'No such number.');
        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This number is disconnected.');
        }

        return $number;
    }

    private function adapter(WhatsAppNumber $number): WhatsAppProvider
    {
        $adapter = $this->providers->for($number->toConnected());
        if (! $adapter->supports(Capability::Templates)) {
            throw Problem::unprocessable('capability-unsupported', 'This number\'s provider does not manage templates.');
        }

        return $adapter;
    }
}
