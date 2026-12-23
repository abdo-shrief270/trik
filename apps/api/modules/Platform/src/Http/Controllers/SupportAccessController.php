<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\Notes;
use Modules\Platform\Application\SupportAccess;

/**
 * Support access (A3, #428): the seller's side (Settings → Team, `workspace.members.manage`) and Trik HQ's request
 * link; internal notes (#429).
 */
final class SupportAccessController
{
    public function show(TenantContext $context, SupportAccess $access): JsonResponse
    {
        return response()->json(['data' => $access->forSeller($context->require())]);
    }

    public function store(Request $request, TenantContext $context, SupportAccess $access): JsonResponse
    {
        $in = $request->validate([
            'mode' => ['required', 'in:view,act'],
            'duration' => ['required', Rule::in(array_keys(SupportAccess::DURATIONS))],
            'request' => ['nullable', 'string', 'size:48', 'alpha_num'],
        ]);

        return response()->json(['data' => $access->grant($context->require(), (string) $request->user()?->getAuthIdentifier(), $in['mode'], $in['duration'], $in['request'] ?? null)], 201);
    }

    public function destroy(Request $request, TenantContext $context, SupportAccess $access): JsonResponse
    {
        return response()->json(['data' => $access->revoke($context->require(), (string) $request->user()?->getAuthIdentifier())]);
    }

    /** What a request link asks for. */
    public function request(string $token, TenantContext $context, SupportAccess $access): JsonResponse
    {
        if (strlen($token) !== 48 || ! ctype_alnum($token)) {
            throw Problem::make(410, 'support-request-expired', 'This request has expired or was already answered. Ask Trik support for a new link.');
        }

        return response()->json(['data' => $access->request($context->require(), $token)]);
    }

    /** Trik HQ: the workspace's access now, and its history of grants and requests (ui-refresh H27). */
    public function history(string $workspace, SupportAccess $access): JsonResponse
    {
        if (! Str::isUuid($workspace) || ! Catalog::table('workspaces')->where('id', $workspace)->exists()) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $access->historyForStaff($workspace)]);
    }

    /** Trik HQ: a link asking the seller for access. */
    public function ask(Request $request, string $workspace, SupportAccess $access): JsonResponse
    {
        if (! Str::isUuid($workspace) || ! Catalog::table('workspaces')->where('id', $workspace)->exists()) {
            throw Problem::notFound();
        }
        $in = $request->validate([
            'mode' => ['required', 'in:view,act'],
            'duration' => ['required', Rule::in(array_keys(SupportAccess::DURATIONS))],
            'message' => ['nullable', 'string', 'max:300'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json(['data' => $access->ask($workspace, $in['mode'], $in['duration'], $in['message'] ?? null, $in['reason'])], 201);
    }

    public function notes(Request $request, Notes $notes): JsonResponse
    {
        [$type, $id] = $this->subject($request);

        return response()->json(['data' => $notes->list($type, $id)]);
    }

    public function addNote(Request $request, Notes $notes): JsonResponse
    {
        [$type, $id] = $this->subject($request);
        $body = (string) $request->validate(['body' => ['required', 'string', 'min:2', 'max:4000']])['body'];

        return response()->json(['data' => $notes->add($type, $id, $body)], 201);
    }

    /** @return array{0: string, 1: string} */
    private function subject(Request $request): array
    {
        $in = $request->validate(['subject_type' => ['required', 'in:workspace,user'], 'subject_id' => ['required', 'uuid']]);
        // reading a subject's notes needs the right to see that subject
        if ($request->user()?->can($in['subject_type'] === 'workspace' ? 'platform.workspaces.view' : 'platform.users.view') !== true) {
            throw Problem::forbidden('forbidden', 'You can\'t see this account.');
        }

        return [$in['subject_type'], $in['subject_id']];
    }
}
