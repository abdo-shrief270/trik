<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\TemplateManager;
use Modules\WhatsApp\Domain\TemplateReview;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/** The template manager (#52): templates made and tracked in Trik, drafts included, across the workspace's numbers. */
final class ManagedTemplateController
{
    public const array STATUSES = ['draft', 'pending', 'approved', 'rejected', 'paused', 'disabled', 'flagged', 'in_appeal'];

    public function index(Request $request, TemplateManager $manager): JsonResponse
    {
        $request->validate([
            'number_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
        ]);
        $page = ManagedTemplate::query()
            ->when($request->filled('number_id'), fn ($q) => $q->where('number_id', $request->string('number_id')->toString()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $tests = WhatsAppNumber::query()->where('is_test', true)->pluck('id')->flip();

        return CursorPage::response($page, fn (ManagedTemplate $t): array => [...$manager->present($t), 'test_number' => $tests->has($t->number_id)]);
    }

    public function store(Request $request, TemplateManager $manager): JsonResponse
    {
        $data = $request->validate([
            'number_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'regex:'.OutgoingMessages::TEMPLATE_NAME],
            'language' => ['required', 'string', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            'category' => ['required', Rule::in(['utility', 'marketing', 'authentication'])],
            ...self::contentRules(),
            'body' => ['required', 'string', 'max:'.TemplateReview::BODY_MAX],
        ]);
        $template = $manager->create($data, $this->actor($request));

        return response()->json(['data' => $this->present($manager, $template)], 201);
    }

    public function show(string $template, TemplateManager $manager): JsonResponse
    {
        return response()->json(['data' => $this->present($manager, $this->find($template))]);
    }

    public function update(Request $request, string $template, TemplateManager $manager): JsonResponse
    {
        $model = $this->find($template);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'regex:'.OutgoingMessages::TEMPLATE_NAME],
            'language' => ['sometimes', 'string', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            'category' => ['sometimes', Rule::in(['utility', 'marketing', 'authentication'])],
            ...self::contentRules(),
            'body' => ['sometimes', 'string', 'max:'.TemplateReview::BODY_MAX],
        ]);

        return response()->json(['data' => $this->present($manager, $manager->update($model, $data, $this->actor($request)))]);
    }

    public function submit(Request $request, string $template, TemplateManager $manager): JsonResponse
    {
        return response()->json(['data' => $this->present($manager, $manager->submit($this->find($template), $this->actor($request)))]);
    }

    public function destroy(Request $request, string $template, TemplateManager $manager): JsonResponse
    {
        $manager->delete($this->find($template), $this->actor($request));

        return response()->json(null, 204);
    }

    /** @return array<string, list<mixed>> */
    private static function contentRules(): array
    {
        return [
            'header' => ['sometimes', 'nullable', 'array:format,text,example'],
            'header.format' => ['required_with:header', Rule::in(TemplateReview::HEADER_FORMATS)],
            'header.text' => ['nullable', 'string', 'max:'.TemplateReview::HEADER_MAX],
            'header.example' => ['nullable', 'string', 'max:2000'],
            'examples' => ['sometimes', 'array', 'max:20'],
            'examples.*' => ['string', 'max:200'],
            'footer' => ['sometimes', 'nullable', 'string', 'max:'.TemplateReview::FOOTER_MAX],
            'buttons' => ['sometimes', 'array', 'max:'.TemplateReview::BUTTONS_MAX],
            'buttons.*' => ['array:type,text,url,phone_number,example'],
            'buttons.*.type' => ['required', Rule::in(TemplateReview::BUTTON_TYPES)],
            'buttons.*.text' => ['required', 'string', 'max:'.TemplateReview::BUTTON_TEXT_MAX],
            // https only, drafts included: the link is shown in the app later (never javascript: or data:)
            'buttons.*.url' => ['nullable', 'string', 'max:2000', 'starts_with:https://'],
            'buttons.*.phone_number' => ['nullable', 'string', 'max:20'],
            'buttons.*.example' => ['nullable', 'string', 'max:2000'],
            'submit' => ['sometimes', 'boolean'],
        ];
    }

    private function find(string $id): ManagedTemplate
    {
        return (Str::isUuid($id) ? ManagedTemplate::query()->find($id) : null) ?? throw Problem::notFound('template-not-found', 'No such template.');
    }

    /** @return array<string, mixed> */
    private function present(TemplateManager $manager, ManagedTemplate $template): array
    {
        return $manager->present($template, WhatsAppNumber::query()->find($template->number_id));
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
