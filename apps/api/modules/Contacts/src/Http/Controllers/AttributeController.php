<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Contacts\Application\ContactAttributes;

/** The workspace's custom contact attributes (#73). */
final class AttributeController
{
    public function index(ContactAttributes $attributes): JsonResponse
    {
        return response()->json(['data' => $attributes->definitions()]);
    }

    public function update(Request $request, ContactAttributes $attributes): JsonResponse
    {
        /** @var array{attributes: list<array{key: string, label: string, type: string, options?: list<string>}>} $data */
        $data = $request->validate(ContactAttributes::rules());
        $actor = $request->user()?->getAuthIdentifier();

        return response()->json(['data' => $attributes->replace(array_values($data['attributes']), is_string($actor) ? $actor : null)]);
    }
}
