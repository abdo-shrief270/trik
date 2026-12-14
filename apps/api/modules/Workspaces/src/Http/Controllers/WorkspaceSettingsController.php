<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Local formats of the workspace (#92): time zone and currency. */
final class WorkspaceSettingsController
{
    public function show(TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        return response()->json(['data' => $locale->get($tenant->require())]);
    }

    public function update(Request $request, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $data = $request->validate([
            'timezone' => ['sometimes', 'string', 'max:64', fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && WorkspaceLocale::validTimezone($value) ? null : $fail('Not a known time zone (IANA name, e.g. Africa/Cairo).')],
            'currency' => ['sometimes', 'string', Rule::in(WorkspaceLocale::CURRENCIES)],
        ]);
        $actor = $request->user()?->getAuthIdentifier();

        /** @var array{timezone?: string, currency?: string} $data */
        return response()->json(['data' => $locale->update($tenant->require(), $data, is_string($actor) ? $actor : null)]);
    }
}
