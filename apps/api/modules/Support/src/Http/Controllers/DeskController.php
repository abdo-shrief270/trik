<?php

declare(strict_types=1);

namespace Modules\Support\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Support\Application\Desk;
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
            CursorPage::perPage($request), CursorPage::cursor($request, ['updated_at' => 'datetime', 'id' => 'uuid']));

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

    public function agents(Desk $desk): JsonResponse
    {
        return response()->json(['data' => $desk->agents()]);
    }

    private function id(string $id): string
    {
        return Str::isUuid($id) ? $id : throw Problem::notFound();
    }
}
