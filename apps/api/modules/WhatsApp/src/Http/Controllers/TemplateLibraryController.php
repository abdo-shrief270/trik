<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\TemplateManager;
use Modules\WhatsApp\Domain\TemplateLibrary;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/** Ready templates (#53): browse, and "use this" (a draft in the workspace). */
final class TemplateLibraryController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'use_case' => ['sometimes', Rule::in(TemplateLibrary::USE_CASES)],
            'dialect' => ['sometimes', Rule::in(TemplateLibrary::DIALECTS)],
        ]);

        return response()->json(['data' => TemplateLibrary::all($data['use_case'] ?? null, $data['dialect'] ?? null)]);
    }

    public function use(Request $request, string $key, TemplateManager $manager): JsonResponse
    {
        $data = $request->validate([
            'number_id' => ['required', 'uuid'],
            'name' => ['sometimes', 'string', 'regex:'.OutgoingMessages::TEMPLATE_NAME],
            'submit' => ['sometimes', 'boolean'],
        ]);
        $template = $manager->useLibrary($key, $data, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $manager->present($template, WhatsAppNumber::query()->find($template->number_id))], 201);
    }
}
