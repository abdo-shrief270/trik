<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Domain\Country;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Local formats of the workspace (#92): time zone and currency; country and calendar (#296, behind `gulf`); and whether it sells without a store (setup). */
final class WorkspaceSettingsController
{
    public function show(TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        return response()->json(['data' => $locale->present($tenant->require())]);
    }

    public function update(Request $request, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $data = $request->validate([
            'timezone' => ['sometimes', 'string', 'max:64', fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && WorkspaceLocale::validTimezone($value) ? null : $fail('Not a known time zone (IANA name, e.g. Africa/Cairo).')],
            'currency' => ['sometimes', 'string', Rule::in(WorkspaceLocale::CURRENCIES)],
            'country' => ['sometimes', 'string', Rule::enum(Country::class)],
            'calendar' => ['sometimes', 'string', Rule::in(WorkspaceLocale::CALENDARS)],
            'without_store' => ['sometimes', 'boolean'],
        ]);
        $workspaceId = $tenant->require();
        // a Gulf country or the Hijri calendar only where `gulf` is on (going back to the defaults always works)
        $gulf = ($data['country'] ?? WorkspaceLocale::DEFAULT_COUNTRY) !== WorkspaceLocale::DEFAULT_COUNTRY
            || ($data['calendar'] ?? WorkspaceLocale::DEFAULT_CALENDAR) !== WorkspaceLocale::DEFAULT_CALENDAR;
        if ($gulf && ! Features::enabled('gulf', $workspaceId)) {
            throw Problem::forbidden('feature-disabled', 'Gulf countries and the Hijri calendar are not available for this workspace yet.');
        }
        $actor = $request->user()?->getAuthIdentifier();

        /** @var array{timezone?: string, currency?: string, country?: string, calendar?: string, without_store?: bool} $data */
        $locale->update($workspaceId, $data, is_string($actor) ? $actor : null);
        if (isset($data['without_store'])) {
            $locale->setWithoutStore($workspaceId, (bool) $data['without_store'], is_string($actor) ? $actor : null);
        }

        return response()->json(['data' => $locale->present($workspaceId)]);
    }
}
