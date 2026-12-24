<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Couriers\Application\CourierProviders;
use Modules\Couriers\Infrastructure\Models\CouriersSettings;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\TemplateLanguages;

/** Delivery updates to customers (#113) and the review request after delivery (#114). */
final class SettingsController
{
    public function show(CourierProviders $providers): JsonResponse
    {
        return response()->json(['data' => [...CouriersSettings::current()->toApi(), 'providers' => $providers->keys()]]);
    }

    public function update(Request $request, TenantContext $tenant, NumberDirectory $numbers, CourierProviders $providers, TemplateLanguages $languages): JsonResponse
    {
        $template = ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'];
        $rules = [
            'updates' => ['sometimes', 'array:'.implode(',', DeliveryStatus::values())],
            'language' => ['sometimes', 'string', 'max:16', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            'number_id' => ['sometimes', 'nullable', 'uuid'],
            'tracking_link' => ['sometimes', 'string', 'in:courier,trik'],
            'review' => ['sometimes', 'array:enabled,delay_hours,template_name,link'],
            'review.enabled' => ['sometimes', 'boolean'],
            'review.delay_hours' => ['sometimes', 'integer', 'between:1,168'],
            'review.template_name' => ['sometimes', ...$template],
            'review.link' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'rescue' => ['sometimes', 'array:enabled,template_name,days'],
            'rescue.enabled' => ['sometimes', 'boolean'],
            'rescue.template_name' => ['sometimes', ...$template],
            'rescue.days' => ['sometimes', 'integer', 'between:1,3'],
        ];
        foreach (DeliveryStatus::values() as $status) {
            $rules["updates.{$status}"] = ['sometimes', 'array:enabled,template_name'];
            $rules["updates.{$status}.enabled"] = ['sometimes', 'boolean'];
            $rules["updates.{$status}.template_name"] = ['sometimes', ...$template];
        }
        $data = $request->validate($rules);

        if (($data['number_id'] ?? null) !== null && ! $numbers->isActive($data['number_id'])) {
            throw Problem::invalid(['number_id' => ['No such connected number in this workspace.']]);
        }

        $settings = CouriersSettings::current();
        $saved = self::templates($settings);
        $updates = $settings->updates;
        $templates = $settings->templates;
        /** @var array<string, array<string, mixed>> $given */
        $given = $data['updates'] ?? [];
        foreach ($given as $status => $change) {
            if (array_key_exists('enabled', $change)) {
                $updates[$status] = (bool) $change['enabled'];
            }
            if (array_key_exists('template_name', $change)) {
                $templates[$status] = $change['template_name'];
            }
        }
        $settings->fill(array_filter([
            'updates' => $updates,
            'templates' => array_filter($templates, fn (mixed $t): bool => is_string($t) && $t !== ''),
            'language' => $data['language'] ?? null,
            'tracking_link' => $data['tracking_link'] ?? null,
        ], fn (mixed $v): bool => $v !== null));
        if (array_key_exists('number_id', $data)) {
            $settings->number_id = $data['number_id'];
        }
        /** @var array<string, mixed> $review */
        $review = $data['review'] ?? [];
        foreach (['enabled' => 'review_enabled', 'delay_hours' => 'review_delay_hours', 'template_name' => 'review_template_name', 'link' => 'review_link'] as $key => $column) {
            if (array_key_exists($key, $review)) {
                $settings->{$column} = $review[$key];
            }
        }

        /** @var array<string, mixed> $rescue */
        $rescue = $data['rescue'] ?? [];
        foreach (['enabled' => 'rescue_enabled', 'template_name' => 'rescue_template_name', 'days' => 'rescue_days'] as $key => $column) {
            if (array_key_exists($key, $rescue)) {
                $settings->{$column} = $rescue[$key];
            }
        }
        $languages->check($settings->number_id, self::templates($settings), $saved);
        $settings->workspace_id = $tenant->require();
        $settings->save();

        return response()->json(['data' => [...$settings->toApi(), 'providers' => $providers->keys()]]);
    }

    /** @return array<string, array{0: string|null, 1: string}> the templates the settings send, with their language */
    private static function templates(CouriersSettings $settings): array
    {
        $names = ['review.template_name' => $settings->review_template_name, 'rescue.template_name' => $settings->rescue_template_name];
        foreach (DeliveryStatus::cases() as $status) {
            $names["updates.{$status->value}.template_name"] = $settings->templateFor($status);
        }

        return array_map(fn (?string $name): array => [$name, $settings->language], $names);
    }
}
