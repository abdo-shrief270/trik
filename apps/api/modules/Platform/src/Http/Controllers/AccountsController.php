<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Platform\Application\Diagnostics;
use Modules\Platform\Application\Overview;
use Modules\Platform\Application\UserDirectory;
use Modules\Platform\Application\WorkspaceDirectory;
use Modules\Platform\Application\WorkspaceFeatures;
use stdClass;

/** Viewing (ADR 0013 §5, A1: #419, #420) and feature flags (#422) in Trik HQ. Metadata only. */
final class AccountsController
{
    public function overview(Request $request, Overview $overview): JsonResponse
    {
        $data = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:90']]);

        return response()->json(['data' => $overview->get((int) ($data['days'] ?? 14))]);
    }

    public function workspaces(Request $request, WorkspaceDirectory $directory): JsonResponse
    {
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:120'], 'include_lab' => ['sometimes', 'boolean']]);

        $page = $directory->search($data['q'] ?? null, (bool) ($data['include_lab'] ?? false), CursorPage::perPage($request), CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));
        $metrics = $directory->metrics(array_values($page->items()));

        return CursorPage::response($page, fn (stdClass $row): array => $directory->present($row, $metrics));
    }

    public function workspace(string $workspace, WorkspaceDirectory $directory): JsonResponse
    {
        $data = Str::isUuid($workspace) ? $directory->find($workspace) : null;

        return response()->json(['data' => $data ?? throw Problem::notFound()]);
    }

    /** On, off, or back to the config default (null). Needs a reason; audited as flags.changed. */
    public function setFeature(Request $request, string $workspace, string $feature, WorkspaceDirectory $directory, WorkspaceFeatures $features): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['present', 'nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $this->requireWorkspace($workspace, $directory);
        if (! in_array($feature, Features::known(), true)) {
            throw Problem::notFound('unknown-feature', 'Unknown feature.');
        }
        $features->set($workspace, $feature, $data['enabled'] === null ? null : (bool) $data['enabled'], $data['reason']);

        return response()->json(['data' => $features->list($workspace)]);
    }

    /** Milestones, problems, team events and staff actions, newest first (#421). */
    public function timeline(string $workspace, WorkspaceDirectory $directory, Diagnostics $diagnostics): JsonResponse
    {
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $diagnostics->timeline($workspace)]);
    }

    /** Recent sends per number (recipient masked, no text), store problems, failed and escalated confirmations (#421). */
    public function diagnostics(string $workspace, WorkspaceDirectory $directory, Diagnostics $diagnostics): JsonResponse
    {
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $diagnostics->diagnostics($workspace)]);
    }

    private function requireWorkspace(string $workspace, WorkspaceDirectory $directory): void
    {
        if (! Str::isUuid($workspace) || ! $directory->exists($workspace)) {
            throw Problem::notFound();
        }
    }

    public function users(Request $request, UserDirectory $directory): JsonResponse
    {
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:120']]);

        $page = $directory->search($data['q'] ?? null, CursorPage::perPage($request), CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (stdClass $row): array => $directory->present($row));
    }

    public function user(string $user, UserDirectory $directory): JsonResponse
    {
        $data = Str::isUuid($user) ? $directory->find($user) : null;

        return response()->json(['data' => $data ?? throw Problem::notFound()]);
    }
}
