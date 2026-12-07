<?php

declare(strict_types=1);

namespace Modules\Support\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Support\Application\SellerTickets;

/** A seller contacts Trik support from the app (D1): their own requests only. */
final class SellerTicketsController
{
    public function index(Request $request, SellerTickets $tickets): JsonResponse
    {
        return response()->json(['data' => $tickets->mine($this->user($request))]);
    }

    public function store(Request $request, SellerTickets $tickets): JsonResponse
    {
        $in = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string', 'min:3', 'max:5000'],
            'context' => ['sometimes', 'array:route,app_version,problem_code,request_id'],
            'context.route' => ['sometimes', 'nullable', 'string', 'max:200'],
            'context.app_version' => ['sometimes', 'nullable', 'string', 'max:40'],
            'context.problem_code' => ['sometimes', 'nullable', 'string', 'max:60', 'regex:/^[a-z0-9-]+$/'],
            'context.request_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);
        $user = $this->user($request);
        // the workspace it's about: the one the app is in, only if the seller is a member of it
        $ws = $request->header('X-Workspace-Id');
        $workspace = is_string($ws) && Str::isUuid($ws) && Catalog::table('workspaces_members')->where('workspace_id', $ws)->where('user_id', $user)->exists() ? $ws : null;
        $context = array_filter([
            ...array_map(fn ($v) => is_string($v) ? $v : null, (array) ($in['context'] ?? [])),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ], fn ($v) => $v !== null && $v !== '');

        /** @var array<string, string> $context */
        return response()->json(['data' => $tickets->open($user, $workspace, $in['subject'], $in['body'], $context)], 201);
    }

    public function show(Request $request, string $ticket, SellerTickets $tickets): JsonResponse
    {
        return response()->json(['data' => $tickets->show($this->user($request), $this->id($ticket))]);
    }

    public function reply(Request $request, string $ticket, SellerTickets $tickets): JsonResponse
    {
        $body = (string) $request->validate(['body' => ['required', 'string', 'min:1', 'max:5000']])['body'];

        return response()->json(['data' => $tickets->reply($this->user($request), $this->id($ticket), $body)]);
    }

    private function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    private function id(string $id): string
    {
        return Str::isUuid($id) ? $id : throw Problem::notFound();
    }
}
