<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Channels\Application\WebsiteButtons;

/** The website chat button (#139). */
final class WebsiteButtonController
{
    public function show(WebsiteButtons $buttons): JsonResponse
    {
        return response()->json(['data' => $buttons->show()]);
    }

    public function save(Request $request, WebsiteButtons $buttons): JsonResponse
    {
        /** @var array{enabled?: bool, chat_link_id: string, position?: string, colour?: string, greeting?: array{ar?: string|null, en?: string|null}, language?: string} $data */
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'chat_link_id' => ['required', 'uuid'],
            'position' => ['sometimes', 'in:right,left'],
            'colour' => ['sometimes', 'in:green,dark,light'],
            'greeting' => ['sometimes', 'array:ar,en'],
            'greeting.*' => ['nullable', 'string', 'max:120'],
            'language' => ['sometimes', 'in:auto,ar,en'],
        ]);
        $id = $request->user()?->getAuthIdentifier();

        return response()->json(['data' => $buttons->save($data, is_string($id) ? $id : null)]);
    }
}
