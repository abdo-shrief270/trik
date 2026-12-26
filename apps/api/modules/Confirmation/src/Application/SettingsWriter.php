<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Team\Application\TeamDirectory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\TemplateLanguages;

/**
 * The one place the confirmation settings are checked and saved: Settings › Confirmation in the app, and the few of them a
 * store's own page may change (StorePages). Inside the workspace.
 */
final class SettingsWriter
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberDirectory $numbers,
        private readonly TeamDirectory $teams,
        private readonly TemplateLanguages $languages,
    ) {}

    /** @return array<string, mixed> validation rules of a change (only the fields sent change) */
    public static function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'number_id' => ['sometimes', 'nullable', 'uuid'],
            'template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'template_language' => ['sometimes', 'string', 'max:16', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            'reminder_template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'reminder_after_minutes' => ['sometimes', 'integer', 'between:5,10080'],
            'max_reminders' => ['sometimes', 'integer', 'between:0,5'],
            'escalate_after_minutes' => ['sometimes', 'integer', 'between:5,10080'],
            'confirmed_reply' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'cancelled_reply' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'change_reply' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'address_capture' => ['sometimes', 'boolean'],
            'address_template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'change_options' => ['sometimes', 'boolean'],
            // the power-ups (WP19): unknown keys are refused (`array:` lists the allowed ones)
            'ladder' => ['sometimes', 'array:quiet_hours,stop_on_reply'],
            'ladder.quiet_hours' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/'],
            'ladder.stop_on_reply' => ['sometimes', 'boolean'],
            'risk_actions' => ['sometimes', 'array:deposit_at,call_at,hold_at'],
            'risk_actions.deposit_at' => ['sometimes', 'nullable', 'integer', 'between:1,100'],
            'risk_actions.call_at' => ['sometimes', 'nullable', 'integer', 'between:1,100'],
            'risk_actions.hold_at' => ['sometimes', 'nullable', 'integer', 'between:1,100'],
            'deposits' => ['sometimes', 'array:mode,value,methods,instructions,expiry_hours'],
            'deposits.mode' => ['sometimes', 'in:fixed,percent'],
            'deposits.value' => ['sometimes', 'integer', 'min:1', 'max:100000000'],
            'deposits.methods' => ['sometimes', 'list', 'min:1', 'max:2'],
            'deposits.methods.*' => ['in:link,manual', 'distinct'],
            'deposits.instructions' => ['sometimes', 'nullable', 'string', 'max:500'],
            'deposits.expiry_hours' => ['sometimes', 'integer', 'between:1,168'],
            'checks' => ['sometimes', 'array:enabled,duplicate_window_hours,duplicate_action,sms_fallback,stock'],
            'checks.enabled' => ['sometimes', 'boolean'],
            'checks.duplicate_window_hours' => ['sometimes', 'integer', 'between:1,720'],
            'checks.duplicate_action' => ['sometimes', 'in:flag,call,hold'],
            'checks.sms_fallback' => ['sometimes', 'boolean'],
            'checks.stock' => ['sometimes', 'boolean'],
            'upsell' => ['sometimes', 'array:enabled,offers'],
            'upsell.enabled' => ['sometimes', 'boolean'],
            'upsell.offers' => ['sometimes', 'list', 'max:3'],
            'upsell.offers.*' => ['array:title,sku,price'],
            'upsell.offers.*.title' => ['required', 'string', 'min:1', 'max:60'],
            'upsell.offers.*.sku' => ['sometimes', 'nullable', 'string', 'max:64'],
            'upsell.offers.*.price' => ['required', 'integer', 'between:0,10000000'],
            'calls' => ['sometimes', 'array:retry_minutes,max_attempts,team_id'],
            'calls.retry_minutes' => ['sometimes', 'integer', 'between:5,1440'],
            'calls.max_attempts' => ['sometimes', 'integer', 'between:1,10'],
            'calls.team_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /** @return array<string, mixed> the settings now, or the defaults */
    public function current(): array
    {
        return ConfirmationSettings::current()->toApi();
    }

    /**
     * One writer of the workspace's settings at a time: whoever compares them with what a person saw decides on the settings
     * as they are (a store page's `expected_revision`). save() takes it itself.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function exclusively(Closure $write): mixed
    {
        return DB::transaction(function () use ($write): mixed {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['confirmation-settings:'.$this->tenant->require()]);

            return $write();
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     * @return array<string, mixed> the settings after
     *
     * @throws Problem 422
     */
    public function save(array $data): array
    {
        return $this->exclusively(fn (): array => $this->write($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function write(array $data): array
    {
        if (($data['number_id'] ?? null) !== null && ! $this->numbers->isActive($data['number_id'])) {
            throw Problem::invalid(['number_id' => ['No such connected number in this workspace.']]);
        }

        $settings = ConfirmationSettings::current();
        $templates = self::templates($settings);
        $sections = array_keys(ConfirmationSettings::DEFAULTS);
        $settings->fill(array_diff_key($data, array_flip($sections)));
        foreach ($sections as $section) {
            if (isset($data[$section]) && is_array($data[$section])) {
                $settings->setAttribute($section, array_replace($settings->section($section), $data[$section]));
            }
        }
        $this->checkPowerups($settings);

        if ($settings->enabled && $settings->template_name === null) {
            throw Problem::invalid(['template_name' => ['Choose the approved confirmation template before turning confirmation on.']]);
        }

        $this->languages->check($settings->number_id, self::templates($settings), $templates);

        $settings->workspace_id = $this->tenant->require();
        $settings->save();

        return $settings->toApi();
    }

    /** @return array<string, array{0: string|null, 1: string}> the templates the settings send, with their language */
    private static function templates(ConfirmationSettings $settings): array
    {
        return array_map(fn (?string $name): array => [$name, $settings->template_language], [
            'template_name' => $settings->template_name, 'reminder_template_name' => $settings->reminder_template_name, 'address_template_name' => $settings->address_template_name,
        ]);
    }

    /** What the field rules alone can't say, on the merged settings. */
    private function checkPowerups(ConfirmationSettings $settings): void
    {
        $deposits = $settings->section('deposits');
        if ($deposits['mode'] === 'percent' && (int) $deposits['value'] > 100) {
            throw Problem::invalid(['deposits.value' => ['A share is 1 to 100 percent.']]);
        }
        if ($deposits['mode'] === 'fixed' && (int) $deposits['value'] < 100) {
            throw Problem::invalid(['deposits.value' => ['A fixed deposit is at least 1 pound (100 piastres).']]);
        }
        $upsell = $settings->section('upsell');
        if ($upsell['enabled'] && $upsell['offers'] === []) {
            throw Problem::invalid(['upsell.offers' => ['Add at least one offer before turning upsell on.']]);
        }
        $team = $settings->section('calls')['team_id'];
        if (is_string($team) && ! $this->teams->exists($team)) {
            throw Problem::invalid(['calls.team_id' => ['No such team in this workspace.']]);
        }
    }
}
