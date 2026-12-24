<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\AccountActions;
use Modules\Platform\Application\Diagnostics;
use Modules\Platform\Application\Overview;
use Modules\Platform\Application\UserDirectory;
use Modules\Platform\Application\WorkspaceAudit;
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
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'include_lab' => QueryFlag::rules(),
            'plan' => ['sometimes', 'nullable', 'string', 'regex:/^([a-z][a-z0-9_-]{1,31}|none)$/'],
            'state' => ['sometimes', 'nullable', Rule::in(WorkspaceDirectory::STATES)],
            'needs_look' => QueryFlag::rules(),
        ]);

        $page = $directory->search($data['q'] ?? null, $request->boolean('include_lab'), CursorPage::perPage($request),
            CursorPage::cursor($request, ['w.created_at' => 'datetime', 'w.id' => 'uuid']), $data['plan'] ?? null, $data['state'] ?? null, $request->boolean('needs_look'));
        $rows = array_values($page->items());
        $metrics = $directory->metrics($rows);
        $signals = $directory->signals($rows);

        return CursorPage::response($page, fn (stdClass $row): array => $directory->present($row, $metrics, $signals));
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
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $this->requireWorkspace($workspace, $directory);
        if (! in_array($feature, Features::known(), true)) {
            throw Problem::notFound('unknown-feature', 'Unknown feature.');
        }
        $endsAt = $data['enabled'] !== null && isset($data['ends_at']) ? CarbonImmutable::parse((string) $data['ends_at']) : null;
        $features->set($workspace, $feature, $data['enabled'] === null ? null : (bool) $data['enabled'], $data['reason'], $endsAt);

        return response()->json(['data' => $features->list($workspace)]);
    }

    /** Every feature of one workspace: on or off, and the rule that decided it (feature flags v2). */
    public function features(string $workspace, WorkspaceDirectory $directory, WorkspaceFeatures $features): JsonResponse
    {
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $features->list($workspace)]);
    }

    /** Milestones, problems, team events and staff actions, newest first (#421). */
    public function timeline(Request $request, string $workspace, WorkspaceDirectory $directory, Diagnostics $diagnostics): JsonResponse
    {
        $group = $request->validate(['group' => ['sometimes', 'nullable', Rule::in(Diagnostics::GROUPS)]])['group'] ?? null;
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $diagnostics->timeline($workspace, $group)]);
    }

    /** Staff and team actions on one workspace, merged, newest first (ui-refresh H28). */
    public function audit(Request $request, string $workspace, WorkspaceDirectory $directory, WorkspaceAudit $audit): JsonResponse
    {
        $in = $request->validate([
            'who' => ['sometimes', Rule::in(WorkspaceAudit::WHO)],
            'action' => ['sometimes', 'string', 'max:80', 'regex:/^[a-z0-9_.]+$/'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:730'],
        ]);
        $this->requireWorkspace($workspace, $directory);
        $page = $audit->page($workspace, $in['who'] ?? 'all', $in['action'] ?? null, isset($in['days']) ? (int) $in['days'] : null,
            CursorPage::perPage($request), CursorPage::cursor($request, ['e.at' => 'datetime', 'e.id' => 'uuid']));

        return CursorPage::response($page, WorkspaceAudit::present(...));
    }

    /** Recent sends per number (recipient masked, no text), store problems, failed and escalated confirmations (#421). */
    public function diagnostics(string $workspace, WorkspaceDirectory $directory, Diagnostics $diagnostics): JsonResponse
    {
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $diagnostics->diagnostics($workspace)]);
    }

    /** API keys and webhooks (#286): metadata from admin_developer_usage() on the workspace's shard. */
    public function developer(string $workspace, WorkspaceDirectory $directory, Diagnostics $diagnostics): JsonResponse
    {
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $diagnostics->developer($workspace)]);
    }

    /** Control actions (#423, #424): each needs a reason; the route needs the permission and a fresh code. */
    public function workspaceAction(Request $request, string $workspace, WorkspaceDirectory $directory, AccountActions $actions): JsonResponse
    {
        $action = (string) $request->route('action');
        $this->requireWorkspace($workspace, $directory);
        $reason = $this->reason($request);
        match ($action) {
            'suspend' => $actions->suspendWorkspace($workspace, $reason),
            'reactivate' => $actions->reactivateWorkspace($workspace, $reason),
            default => throw Problem::notFound(),
        };

        return response()->json(['data' => $directory->find($workspace)]);
    }

    public function disconnect(Request $request, string $workspace, string $id, WorkspaceDirectory $directory, AccountActions $actions): JsonResponse
    {
        // by name: Laravel passes scalar route parameters by position, with route defaults after the URL's own
        $kind = (string) $request->route('kind');
        $this->requireWorkspace($workspace, $directory);
        if (! Str::isUuid($id)) {
            throw Problem::notFound();
        }
        $reason = $this->reason($request);
        $kind === 'numbers' ? $actions->disconnectNumber($workspace, $id, $reason) : $actions->disconnectStore($workspace, $id, $reason);

        return response()->json(['data' => $directory->find($workspace)]);
    }

    public function userAction(Request $request, string $user, UserDirectory $directory, AccountActions $actions): JsonResponse
    {
        $action = (string) $request->route('action');
        if (! Str::isUuid($user) || $directory->find($user) === null) {
            throw Problem::notFound();
        }
        $reason = $this->reason($request);
        $result = match ($action) {
            'suspend' => $actions->suspendUser($user, $reason),
            'reactivate' => $actions->reactivateUser($user, $reason),
            'revoke-sessions' => ['revoked' => $actions->revokeSessions($user, $reason)],
            'unlock' => ['was_locked' => $actions->unlockSignIn($user, $reason)],
            'resend-verification' => ['sent' => $actions->resendVerification($user, $reason)],
            'reset-two-factor' => $actions->resetTwoFactor($user, $reason, $request->validate([
                'identity_checks' => ['required', 'array:email_code,whatsapp_code'],
                'identity_checks.email_code' => ['required', 'boolean'],
                'identity_checks.whatsapp_code' => ['required', 'boolean'],
            ])['identity_checks']),
            'change-email' => $actions->changeEmail($user, (string) $request->validate(['email' => ['required', 'email:rfc', 'max:255']])['email'], $reason),
            default => throw Problem::notFound(),
        };

        return response()->json(['data' => $directory->find($user), 'result' => is_array($result) ? $result : null]);
    }

    private function reason(Request $request): string
    {
        return (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
    }

    private function requireWorkspace(string $workspace, WorkspaceDirectory $directory): void
    {
        if (! Str::isUuid($workspace) || ! $directory->exists($workspace)) {
            throw Problem::notFound();
        }
    }

    public function users(Request $request, UserDirectory $directory): JsonResponse
    {
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'filter' => ['sometimes', 'nullable', Rule::in(UserDirectory::FILTERS)],
        ]);

        $page = $directory->search($data['q'] ?? null, CursorPage::perPage($request), CursorPage::cursor($request, ['u.created_at' => 'datetime', 'u.id' => 'uuid']), $data['filter'] ?? null);

        return CursorPage::response($page, fn (stdClass $row): array => $directory->present($row));
    }

    public function user(string $user, UserDirectory $directory): JsonResponse
    {
        $data = Str::isUuid($user) ? $directory->find($user) : null;

        return response()->json(['data' => $data ?? throw Problem::notFound()]);
    }
}
