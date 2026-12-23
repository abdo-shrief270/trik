<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Platform\Application\WhatsNew;

/** What's new (ui-refresh A11): sellers read it with an unread count; staff publish and withdraw entries in Trik HQ. */
final class WhatsNewController
{
    public function mine(Request $request, WhatsNew $whatsNew): JsonResponse
    {
        return response()->json($whatsNew->forUser((string) $request->user()?->getAuthIdentifier()));
    }

    public function seen(Request $request, WhatsNew $whatsNew): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $whatsNew->markSeen($userId);

        return response()->json($whatsNew->forUser($userId));
    }

    public function index(WhatsNew $whatsNew): JsonResponse
    {
        return response()->json(['data' => $whatsNew->all()]);
    }

    public function store(Request $request, WhatsNew $whatsNew): JsonResponse
    {
        $in = $request->validate([
            'kind' => ['required', 'in:new,improved,fixed'],
            'version' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^v?\d+\.\d+(\.\d+)?$/'],
            'title_ar' => ['required', 'string', 'min:3', 'max:120'],
            'title_en' => ['required', 'string', 'min:3', 'max:120'],
            'body_ar' => ['required', 'string', 'min:3', 'max:500'],
            'body_en' => ['required', 'string', 'min:3', 'max:500'],
            // a path inside the web app ("Show me"), never another site (`//host` neither)
            'link' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:#^/(?!/)[a-z0-9/_-]*$#D'],
            'published_at' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $reason = $in['reason'];
        unset($in['reason']);

        /** @var array{kind: string, version?: string|null, title_ar: string, title_en: string, body_ar: string, body_en: string, link?: string|null, published_at?: string|null} $in */
        return response()->json(['data' => $whatsNew->publish($in, $reason)], 201);
    }

    public function withdraw(Request $request, string $entry, WhatsNew $whatsNew): JsonResponse
    {
        if (! Str::isUuid($entry)) {
            throw Problem::notFound();
        }
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $whatsNew->withdraw($entry, $reason)]);
    }
}
