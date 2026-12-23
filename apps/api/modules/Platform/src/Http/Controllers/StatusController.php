<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\StatusPage;

/** The status page's data (#440): public `GET /v1/status`, and incidents and maintenance for staff. */
final class StatusController
{
    /** Public, no sign-in: read by the status Worker every minute. Cached 30 s here and by anyone in between. */
    public function show(StatusPage $status): JsonResponse
    {
        return response()->json(['data' => $status->public()])
            ->header('Cache-Control', 'public, max-age=30');
    }

    public function index(Request $request, StatusPage $status): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', 'nullable', 'in:incident,maintenance']])['kind'] ?? null;

        return response()->json(['data' => $status->recent($kind), 'computed' => $status->computed()]);
    }

    /** Public, no sign-in: every incident and maintenance of the last 12 months (ui-refresh C10), one kind or both. */
    public function history(Request $request, StatusPage $status): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', 'nullable', 'in:incident,maintenance']])['kind'] ?? null;

        return response()->json(['data' => $status->history($kind)])->header('Cache-Control', 'public, max-age=60');
    }

    /** Public, no sign-in: one incident with its updates (ui-refresh C11). */
    public function incident(string $incident, StatusPage $status): JsonResponse
    {
        if (! Str::isUuid($incident)) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $status->publicIncident($incident)])->header('Cache-Control', 'public, max-age=60');
    }

    public function store(Request $request, StatusPage $status): JsonResponse
    {
        $in = $request->validate([
            'kind' => ['required', 'in:incident,maintenance'],
            'status' => ['required', Rule::in([...StatusPage::INCIDENT_STATUSES, ...StatusPage::MAINTENANCE_STATUSES])],
            'impact' => ['required', 'in:none,minor,major,critical'],
            'components' => ['required', 'array', 'min:1'],
            'components.*' => ['required', Rule::in(StatusPage::COMPONENTS), 'distinct'],
            'title_ar' => ['required', 'string', 'min:3', 'max:200'],
            'title_en' => ['required', 'string', 'min:3', 'max:200'],
            'body_ar' => ['required', 'string', 'min:3', 'max:2000'],
            'body_en' => ['required', 'string', 'min:3', 'max:2000'],
            'scheduled_start' => ['nullable', 'date'],
            'scheduled_end' => ['nullable', 'date'],
            ...self::safeText(),
        ]);

        /** @var array{kind: string, status: string, impact: string, components: list<string>, title_ar: string, title_en: string, body_ar: string, body_en: string, scheduled_start?: string|null, scheduled_end?: string|null, safe_ar?: string|null, safe_en?: string|null} $in */
        return response()->json(['data' => $status->open($in)], 201);
    }

    public function update(Request $request, string $incident, StatusPage $status): JsonResponse
    {
        if (! Str::isUuid($incident)) {
            throw Problem::notFound();
        }
        $in = $request->validate([
            'status' => ['required', Rule::in([...StatusPage::INCIDENT_STATUSES, ...StatusPage::MAINTENANCE_STATUSES])],
            'body_ar' => ['required', 'string', 'min:3', 'max:2000'],
            'body_en' => ['required', 'string', 'min:3', 'max:2000'],
            'impact' => ['nullable', 'in:none,minor,major,critical'],
            'components' => ['nullable', 'array', 'min:1'],
            'components.*' => ['required', Rule::in(StatusPage::COMPONENTS), 'distinct'],
            ...self::safeText(),
        ]);

        /** @var array{status: string, body_ar: string, body_en: string, impact?: string|null, components?: list<string>|null, safe_ar?: string|null, safe_en?: string|null} $in */
        return response()->json(['data' => $status->update($incident, $in)]);
    }

    /** @return array<string, list<string>> "what is safe" (C11): both languages or neither; null in both clears it */
    private static function safeText(): array
    {
        return [
            'safe_ar' => ['nullable', 'required_with:safe_en', 'string', 'min:3', 'max:500'],
            'safe_en' => ['nullable', 'required_with:safe_ar', 'string', 'min:3', 'max:500'],
        ];
    }
}
