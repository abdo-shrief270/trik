<?php

declare(strict_types=1);

namespace Modules\Ai\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Ai\Application\AgentControl;
use Modules\Ai\Application\AgentSettings;
use Modules\Ai\Application\AiMeter;
use Modules\Ai\Application\Results;
use Modules\Ai\Application\Review;
use Modules\Ai\Infrastructure\Models\AiSettings;
use Modules\Ai\Infrastructure\Models\Answer;

/** The agent's settings and budget, usage, results, review queue, audit trail and per-conversation control. */
final class AgentController
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function settings(): JsonResponse
    {
        $this->eitherFeature();

        return response()->json(['data' => AgentSettings::present(AiSettings::current())]);
    }

    public function updateSettings(Request $request, AgentSettings $settings): JsonResponse
    {
        $this->eitherFeature();
        $data = $request->validate(AgentSettings::rules());
        $saved = $settings->update($data, (string) $request->user()?->getAuthIdentifier(), $this->tenant->require());

        return response()->json(['data' => AgentSettings::present($saved)]);
    }

    public function usage(AiMeter $meter): JsonResponse
    {
        $this->eitherFeature();

        return response()->json(['data' => $meter->summary()]);
    }

    public function results(Request $request, Results $results): JsonResponse
    {
        $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $to = $request->filled('to') ? CarbonImmutable::createFromFormat('Y-m-d', $request->string('to')->toString(), 'UTC') : CarbonImmutable::now('UTC');
        $from = $request->filled('from') ? CarbonImmutable::createFromFormat('Y-m-d', $request->string('from')->toString(), 'UTC') : $to?->subDays(29);
        if ($from === null || $to === null || $from->diffInDays($to) > 366) {
            throw Problem::invalid(['from' => ['Choose a period of at most a year.']]);
        }

        return response()->json(['data' => $results->between($from, $to)]);
    }

    public function answers(Request $request): JsonResponse
    {
        $request->validate([
            'outcome' => ['sometimes', Rule::in(['replied', 'handed_off', 'skipped', 'failed', 'pending'])],
            'review_status' => ['sometimes', Rule::in(['pending', 'approved', 'corrected', 'rejected'])],
            'conversation_id' => ['sometimes', 'uuid'],
        ]);
        $page = Answer::query()
            ->when($request->filled('outcome'), fn ($q) => $q->where('outcome', $request->string('outcome')->toString()))
            ->when($request->filled('review_status'), fn ($q) => $q->where('review_status', $request->string('review_status')->toString()))
            ->when($request->filled('conversation_id'), fn ($q) => $q->where('conversation_id', $request->string('conversation_id')->toString()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Answer $a): array => $a->toApi());
    }

    public function review(Request $request, string $answer, Review $review): JsonResponse
    {
        /** @var array{status: string, rating?: int|null, corrected_text?: string|null, add_to_knowledge?: bool} $data */
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'corrected', 'rejected'])],
            'rating' => ['nullable', 'integer', Rule::in([-1, 1])],
            'corrected_text' => ['nullable', 'string', 'max:2000'],
            'add_to_knowledge' => ['sometimes', 'boolean'],
        ]);
        $found = Str::isUuid($answer) ? Answer::query()->find($answer) : null;
        if ($found === null) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $review->review($found, $data, (string) $request->user()?->getAuthIdentifier(), $this->tenant->require())->toApi()]);
    }

    /** The audit trail of AI actions (#259), newest first. */
    public function actions(Request $request): JsonResponse
    {
        $request->validate(['answer_id' => ['sometimes', 'uuid'], 'conversation_id' => ['sometimes', 'uuid']]);
        $page = DB::table('ai_actions')
            ->when($request->filled('answer_id'), fn ($q) => $q->where('answer_id', $request->string('answer_id')->toString()))
            ->when($request->filled('conversation_id'), fn ($q) => $q->where('conversation_id', $request->string('conversation_id')->toString()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (\stdClass $r): array => [
            'id' => (string) $r->id, 'answer_id' => $r->answer_id, 'conversation_id' => $r->conversation_id, 'actor' => (string) $r->actor,
            'user_id' => $r->user_id, 'action' => (string) $r->action, 'status' => (string) $r->status, 'code' => $r->code,
            'input' => json_decode((string) $r->input, true), 'result' => json_decode((string) $r->result, true),
            'created_at' => CarbonImmutable::parse((string) $r->created_at)->utc()->toIso8601String(),
        ]);
    }

    public function conversation(string $conversation, AgentControl $control): JsonResponse
    {
        return response()->json(['data' => $control->state(self::uuid($conversation))->toApi()]);
    }

    public function pause(Request $request, string $conversation, AgentControl $control): JsonResponse
    {
        return response()->json(['data' => $control->set(self::uuid($conversation), 'paused', (string) $request->user()?->getAuthIdentifier())->toApi()]);
    }

    public function resume(Request $request, string $conversation, AgentControl $control): JsonResponse
    {
        return response()->json(['data' => $control->set(self::uuid($conversation), 'active', (string) $request->user()?->getAuthIdentifier())->toApi()]);
    }

    private static function uuid(string $id): string
    {
        return Str::isUuid($id) ? $id : throw Problem::notFound();
    }

    /** Settings and usage serve both features (the persona and the budget apply to the assistant too). */
    private function eitherFeature(): void
    {
        $ws = $this->tenant->require();
        if (! Features::enabled('ai_assist', $ws) && ! Features::enabled('ai_agent', $ws)) {
            throw Problem::notFound();
        }
    }
}
