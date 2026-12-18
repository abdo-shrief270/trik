<?php

declare(strict_types=1);

namespace Modules\Compliance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Compliance\Application\Retention;

/** Retention settings (#294). */
final class RetentionController
{
    public function show(Retention $retention): JsonResponse
    {
        return response()->json(['data' => $retention->get()]);
    }

    public function update(Request $request, Retention $retention): JsonResponse
    {
        /** @var array{conversations_days?: int|null, media_days?: int|null, logs_days?: int|null} $data */
        $data = $request->validate([
            'conversations_days' => ['sometimes', 'nullable', 'integer'],
            'media_days' => ['sometimes', 'nullable', 'integer'],
            'logs_days' => ['sometimes', 'nullable', 'integer'],
        ]);

        return response()->json(['data' => $retention->update($data, (string) $request->user()?->getAuthIdentifier())]);
    }
}
