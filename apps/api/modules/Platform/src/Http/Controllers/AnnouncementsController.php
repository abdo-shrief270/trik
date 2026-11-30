<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Platform\Application\Announcements;
use stdClass;

/** Announcements and maintenance mode (#434): staff write them in Trik HQ; sellers read what applies to them. */
final class AnnouncementsController
{
    /** GET /v1/announcements, for any signed-in user. */
    public function mine(Request $request, Announcements $announcements): JsonResponse
    {
        return response()->json($announcements->forUser((string) $request->user()?->getAuthIdentifier()));
    }

    public function index(Request $request, Announcements $announcements): JsonResponse
    {
        $page = $announcements->list(CursorPage::perPage($request), CursorPage::cursor($request, ['starts_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (stdClass $a): array => $announcements->present($a));
    }

    public function store(Request $request, Announcements $announcements): JsonResponse
    {
        $in = $request->validate([
            'tone' => ['required', 'in:info,warning,incident'],
            'body_ar' => ['required', 'string', 'min:3', 'max:500'],
            'body_en' => ['required', 'string', 'min:3', 'max:500'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'workspace_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'workspace_ids.*' => ['uuid', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $reason = $in['reason'];
        unset($in['reason']);

        /** @var array{tone: string, body_ar: string, body_en: string, starts_at?: string|null, ends_at?: string|null, workspace_ids?: list<string>|null} $in */
        return response()->json(['data' => $announcements->create($in, $reason)], 201);
    }

    public function end(Request $request, string $announcement, Announcements $announcements): JsonResponse
    {
        if (! Str::isUuid($announcement)) {
            throw Problem::notFound();
        }
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $announcements->end($announcement, $reason)]);
    }

    public function maintenance(Announcements $announcements): JsonResponse
    {
        return response()->json(['data' => $announcements->maintenance()]);
    }

    public function setMaintenance(Request $request, Announcements $announcements): JsonResponse
    {
        $in = $request->validate([
            'enabled' => ['required', 'boolean'],
            'message_ar' => ['required_if_accepted:enabled', 'nullable', 'string', 'min:3', 'max:500'],
            'message_en' => ['required_if_accepted:enabled', 'nullable', 'string', 'min:3', 'max:500'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json(['data' => $announcements->setMaintenance((bool) $in['enabled'], $in['message_ar'] ?? null, $in['message_en'] ?? null, $in['reason'])]);
    }
}
