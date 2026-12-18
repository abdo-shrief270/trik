<?php

declare(strict_types=1);

namespace Modules\Ai\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Ai\Application\Assist;
use Modules\Ai\Application\Transcripts;
use Modules\Ai\Domain\TemplateCategoryAdvisor;

/** The assistant in the inbox (#233, #234, #232) and the template category advisor (#266). Behind `ai_assist`. */
final class AssistController
{
    use ModelErrors;

    public function __construct(private readonly TenantContext $tenant) {}

    public function suggestion(Request $request, string $conversation, Assist $assist): JsonResponse
    {
        $this->conversationAccess($request, $conversation);

        return response()->json(['data' => self::model(fn (): array => $assist->suggestReply($conversation, (string) $request->user()?->getAuthIdentifier()))]);
    }

    public function summary(Request $request, string $conversation, Assist $assist): JsonResponse
    {
        $this->conversationAccess($request, $conversation);

        return response()->json(['data' => self::model(fn (): array => $assist->summary($conversation, (string) $request->user()?->getAuthIdentifier()))]);
    }

    public function compose(Request $request, Assist $assist): JsonResponse
    {
        /** @var array{operation: 'rewrite'|'spelling'|'translate', text: string, tone?: string|null, target_language?: string|null} $data */
        $data = $request->validate([
            'operation' => ['required', Rule::in(Assist::OPERATIONS)],
            'text' => ['required', 'string', 'max:4000'],
            'tone' => ['nullable', Rule::in(Assist::TONES)],
            'target_language' => ['nullable', 'required_if:operation,translate', Rule::in(['ar', 'en'])],
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();
        self::throttle($this->tenant->require(), $user);

        return response()->json(['data' => self::model(fn (): array => $assist->compose($data['operation'], $data['text'], $data['tone'] ?? null, $data['target_language'] ?? null, $user))]);
    }

    public function showTranscript(string $message, Transcripts $transcripts): JsonResponse
    {
        $found = Str::isUuid($message) ? $transcripts->find($message) : null;

        return response()->json(['data' => $found ?? throw Problem::notFound()]);
    }

    public function transcribe(Request $request, string $message, Transcripts $transcripts): JsonResponse
    {
        if (! Str::isUuid($message)) {
            throw Problem::notFound();
        }
        self::throttle($this->tenant->require(), (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => self::model(fn (): array => $transcripts->transcribe($message))]);
    }

    public function templateCategory(Request $request): JsonResponse
    {
        /** @var array{body: string, header?: string|null, footer?: string|null, buttons?: list<string>, category?: string|null} $data */
        $data = $request->validate([
            'body' => ['required', 'string', 'max:1024'],
            'header' => ['nullable', 'string', 'max:60'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['sometimes', 'array', 'max:10'], 'buttons.*' => ['string', 'max:25'],
            'category' => ['nullable', Rule::in(['marketing', 'utility', 'authentication', 'MARKETING', 'UTILITY', 'AUTHENTICATION'])],
        ]);

        return response()->json(['data' => TemplateCategoryAdvisor::advise($data['body'], $data['header'] ?? null, $data['footer'] ?? null, array_values($data['buttons'] ?? []), $data['category'] ?? null)]);
    }

    /** The conversation must be this workspace's, and the person must see conversations; then the rate limit. */
    private function conversationAccess(Request $request, string $conversation): void
    {
        if (! Str::isUuid($conversation)) {
            throw Problem::notFound();
        }
        if (! Gate::allows('inbox.conversations.view')) {
            throw Problem::forbidden('missing-permission', 'You need the inbox.conversations.view permission in this workspace.');
        }
        self::throttle($this->tenant->require(), (string) $request->user()?->getAuthIdentifier());
    }
}
