<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Workspaces\Application\ActiveOrganization;
use Modules\Workspaces\Application\WorkspaceTransfers;

/** Moving a workspace between organizations (#373): both owners consent. */
final class OrganizationTransferController
{
    public function index(ActiveOrganization $active, WorkspaceTransfers $transfers): JsonResponse
    {
        return response()->json(['data' => $transfers->list($active->id())]);
    }

    public function store(Request $request, string $workspace, ActiveOrganization $active, WorkspaceTransfers $transfers): JsonResponse
    {
        $data = $request->validate([
            'to_organization_id' => ['required', 'uuid'],
            'memberships' => ['required', 'string', Rule::in(['keep', 'remove'])],
        ]);

        return response()->json(['data' => $transfers->request($active->id(), $workspace, $data['to_organization_id'], $data['memberships'], $this->actor($request))], 201);
    }

    public function accept(Request $request, string $transfer, ActiveOrganization $active, WorkspaceTransfers $transfers): JsonResponse
    {
        return response()->json(['data' => $transfers->accept($active->id(), $transfer, $this->actor($request))]);
    }

    public function destroy(Request $request, string $transfer, ActiveOrganization $active, WorkspaceTransfers $transfers): JsonResponse
    {
        return response()->json(['data' => $transfers->close($active->id(), $transfer, $this->actor($request))]);
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
