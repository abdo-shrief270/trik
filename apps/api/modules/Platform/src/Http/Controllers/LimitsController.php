<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Limits\Limit;
use App\Support\Limits\LimitScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Platform\Application\LimitOverrides;
use Modules\Platform\Application\WorkspaceDirectory;

/** Per-account limit overrides in Trik HQ (#424): read with platform.workspaces.view, change with platform.accounts.manage. */
final class LimitsController
{
    public function workspace(string $workspace, WorkspaceDirectory $directory, LimitOverrides $limits): JsonResponse
    {
        $this->requireSubject(LimitScope::Workspace, $workspace, $directory);

        return response()->json(['data' => $limits->list(LimitScope::Workspace, $workspace)]);
    }

    public function updateWorkspace(Request $request, string $workspace, string $key, WorkspaceDirectory $directory, LimitOverrides $limits): JsonResponse
    {
        return $this->update($request, LimitScope::Workspace, $workspace, $key, $directory, $limits);
    }

    public function organization(string $organization, WorkspaceDirectory $directory, LimitOverrides $limits): JsonResponse
    {
        $this->requireSubject(LimitScope::Organization, $organization, $directory);

        return response()->json(['data' => $limits->list(LimitScope::Organization, $organization)]);
    }

    public function updateOrganization(Request $request, string $organization, string $key, WorkspaceDirectory $directory, LimitOverrides $limits): JsonResponse
    {
        return $this->update($request, LimitScope::Organization, $organization, $key, $directory, $limits);
    }

    /** A value (0 to 1,000,000) or null to clear the override; a reason either way. Audited as limit.changed. */
    private function update(Request $request, LimitScope $scope, string $subject, string $key, WorkspaceDirectory $directory, LimitOverrides $limits): JsonResponse
    {
        $this->requireSubject($scope, $subject, $directory);
        $limit = Limit::tryFrom($key);
        if ($limit === null || $limit->scope() !== $scope) {
            throw Problem::notFound('unknown-limit-key', 'Unknown limit.');
        }
        $data = $request->validate([
            // strict: true, "12" and 12.0 are not numbers of anything
            'value' => ['present', 'nullable', 'integer:strict', 'min:0', 'max:'.Limit::MAX],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $limits->set($limit, $subject, $data['value'] === null ? null : (int) $data['value'], (string) $data['reason'],
            $request->user()?->can('platform.limits.above_ceiling') === true);

        return response()->json(['data' => $limits->list($scope, $subject)]);
    }

    private function requireSubject(LimitScope $scope, string $id, WorkspaceDirectory $directory): void
    {
        $exists = Str::isUuid($id) && ($scope === LimitScope::Workspace ? $directory->exists($id) : $directory->organizationExists($id));
        if (! $exists) {
            throw Problem::notFound();
        }
    }
}
