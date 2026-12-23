<?php

declare(strict_types=1);

namespace Modules\Support\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\SupportAccess;
use Modules\Support\Application\Desk;
use Modules\Support\Application\SavedReplies;
use stdClass;

/** Trik HQ → Desk (D1, D2): the queue, a ticket, replies and notes, triage. */
final class DeskController
{
    public function index(Request $request, Desk $desk): JsonResponse
    {
        $q = $request->validate([
            'view' => ['sometimes', Rule::in(Desk::VIEWS)],
            'status' => ['sometimes', 'in:new,open,waiting,solved,closed'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        $page = $desk->queue($q['view'] ?? 'open', $q['status'] ?? null, $q['priority'] ?? null, $q['q'] ?? null,
            CursorPage::perPage($request), CursorPage::cursor($request, ['t.updated_at' => 'datetime', 't.id' => 'uuid']));

        $res = CursorPage::response($page, fn (stdClass $t): array => $desk->row($t));
        $body = (array) $res->getData(true);
        $body['meta'] = [...(array) ($body['meta'] ?? []), 'counts' => $desk->counts()];

        return response()->json($body);
    }

    public function show(string $ticket, Desk $desk): JsonResponse
    {
        return response()->json(['data' => $desk->show($this->id($ticket))]);
    }

    public function post(Request $request, string $ticket, Desk $desk): JsonResponse
    {
        $in = $request->validate(['body' => ['required', 'string', 'min:1', 'max:5000'], 'internal' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $desk->post($this->id($ticket), $in['body'], (bool) ($in['internal'] ?? false))], 201);
    }

    public function update(Request $request, string $ticket, Desk $desk): JsonResponse
    {
        $in = $request->validate([
            'status' => ['sometimes', 'in:new,open,waiting,solved,closed'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/'],
            'assignee_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        /** @var array{status?: string, priority?: string, reason?: string|null, assignee_id?: string|null} $in */
        return response()->json(['data' => $desk->update($this->id($ticket), $in)]);
    }

    /** Puts a support access link on the ticket (ui-refresh H9). The route needs `platform.support.session`; this, also `reply`. */
    public function access(Request $request, string $ticket, Desk $desk): JsonResponse
    {
        if (! Gate::allows('platform.desk.reply')) {
            throw Problem::forbidden('missing-permission', 'Your platform role doesn\'t include platform.desk.reply.');
        }
        $in = $request->validate([
            'mode' => ['required', 'in:view,act'],
            'duration' => ['required', Rule::in(array_keys(SupportAccess::DURATIONS))],
            'message' => ['nullable', 'string', 'max:300'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json(['data' => $desk->askAccess($this->id($ticket), $in['mode'], $in['duration'], $in['message'] ?? null, $in['reason'] ?? null)], 201);
    }

    public function savedReplies(Request $request, SavedReplies $replies): JsonResponse
    {
        $language = $request->validate(['language' => ['sometimes', 'nullable', 'in:ar,en']])['language'] ?? null;

        return response()->json(['data' => $replies->list($language)]);
    }

    public function createSavedReply(Request $request, SavedReplies $replies): JsonResponse
    {
        /** @var array{title: string, body: string, language?: string|null} $in */
        $in = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:80'],
            'body' => ['required', 'string', 'min:1', 'max:5000'],
            'language' => ['sometimes', 'nullable', 'in:ar,en'],
        ]);

        return response()->json(['data' => $replies->create($in)], 201);
    }

    public function updateSavedReply(Request $request, string $reply, SavedReplies $replies): JsonResponse
    {
        /** @var array{title?: string, body?: string, language?: string|null} $in */
        $in = $request->validate([
            'title' => ['sometimes', 'string', 'min:2', 'max:80'],
            'body' => ['sometimes', 'string', 'min:1', 'max:5000'],
            'language' => ['sometimes', 'nullable', 'in:ar,en'],
        ]);

        return response()->json(['data' => $replies->update($this->id($reply), $in)]);
    }

    public function deleteSavedReply(string $reply, SavedReplies $replies): Response
    {
        $replies->delete($this->id($reply));

        return response()->noContent();
    }

    public function agents(Desk $desk): JsonResponse
    {
        return response()->json(['data' => $desk->agents()]);
    }

    private function id(string $id): string
    {
        return Str::isUuid($id) ? $id : throw Problem::notFound();
    }
}
