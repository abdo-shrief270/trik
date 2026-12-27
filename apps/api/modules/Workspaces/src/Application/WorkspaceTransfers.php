<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Http\Problem;
use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardMirror;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Workspaces\Application\Events\WorkspaceTransferred;
use Modules\Workspaces\Domain\OrganizationRole;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\Invitation;
use Modules\Workspaces\Infrastructure\Models\OrganizationMember;
use Modules\Workspaces\Infrastructure\Models\Workspace;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/**
 * Moving a workspace to another organization (#373, ADR 0012 phase 2). Both organizations' owners consent: the source's
 * owner asks (naming the target organization's id, which its owner gives them), the target's owner accepts or declines
 * within 7 days; either side can call it off while it waits. On acceptance, in one catalog transaction:
 *  - the workspace joins the target organization (and its row is copied to its shard);
 *  - memberships: `keep` leaves the workspace's people in it, and adds them to the target organization as members (no
 *    organization powers); `remove` takes everyone out, withdraws the invitations still open and (Developer, on
 *    WorkspaceTransferred, after the commit) revokes the workspace's API keys and switches off its webhooks, so the
 *    previous owners keep no way in. Either way the accepting owner becomes the workspace's owner;
 *  - billing moves with it: the plan, subscription, usage, invoices and payment methods are the workspace's own
 *    (ADR 0012: billed per workspace), so they follow unchanged; from now on the target organization's billing contact
 *    and consolidated invoices view cover it, and the source organization no longer sees its invoices;
 *  - both organization logs and the workspace's own log record it.
 *
 * Shard-safe: an organization's workspaces share a shard (its reports read them together), so a workspace moves only to
 * an organization whose workspaces are on its shard (or that has none); otherwise 409 `transfer-cross-shard`. With one
 * database (production today) that always holds. Lab (sandbox) workspaces don't move, nor do suspended ones or ones with
 * a deletion open in Trik HQ (#427): asking and accepting both check.
 *
 * @phpstan-type Row array{id: string, workspace_id: string, from_organization_id: string, to_organization_id: string, memberships: string, status: string, requested_by: string|null, decided_by: string|null, expires_at: string, created_at: string, decided_at: string|null}
 */
final class WorkspaceTransfers
{
    public const int EXPIRES_DAYS = 7;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly ShardMirror $mirror,
        private readonly AccountLimits $limits,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array<string, mixed> */
    public function request(string $fromOrgId, string $workspaceId, string $toOrgId, string $memberships, string $actorId): array
    {
        return Catalog::transaction(function () use ($fromOrgId, $workspaceId, $toOrgId, $memberships, $actorId): array {
            $workspace = Workspace::query()->whereKey($workspaceId)->where('organization_id', $fromOrgId)->lockForUpdate()->first();
            if ($workspace === null) {
                throw Problem::notFound('workspace-not-found', 'No such workspace in this organization.');
            }
            if ($toOrgId === $fromOrgId) {
                throw Problem::invalid(['to_organization_id' => ['The workspace is already in this organization.']]);
            }
            if (! Catalog::table('workspaces_organizations')->where('id', $toOrgId)->exists()) {
                throw Problem::invalid(['to_organization_id' => ['No such organization: ask its owner for its id.']]);
            }
            $this->movable($workspace);
            $this->sameShard($workspace, $toOrgId);

            // a request past its time no longer holds the workspace
            Catalog::table('workspaces_transfers')->where('workspace_id', $workspaceId)->where('status', 'pending')
                ->where('expires_at', '<=', now())->update(['status' => 'expired']);
            if (Catalog::table('workspaces_transfers')->where('workspace_id', $workspaceId)->where('status', 'pending')->exists()) {
                throw Problem::conflict('transfer-open', 'This workspace already has a transfer waiting for an answer.');
            }

            $id = (string) Str::uuid7();
            Catalog::table('workspaces_transfers')->insert([
                'id' => $id, 'workspace_id' => $workspaceId, 'from_organization_id' => $fromOrgId, 'to_organization_id' => $toOrgId,
                'memberships' => $memberships, 'status' => 'pending', 'requested_by' => $actorId,
                'expires_at' => now()->addDays(self::EXPIRES_DAYS), 'created_at' => now(),
            ]);
            $data = ['transfer_id' => $id, 'from_organization_id' => $fromOrgId, 'to_organization_id' => $toOrgId, 'memberships' => $memberships, 'workspace_name' => $workspace->name];
            $this->audit->organization($fromOrgId, 'workspace.transfer_requested', $actorId, workspaceId: $workspaceId, data: $data);
            $this->audit->organization($toOrgId, 'workspace.transfer_requested', $actorId, workspaceId: $workspaceId, data: $data);

            return $this->one($id, $fromOrgId);
        });
    }

    /**
     * The organization's transfers, out and in, newest first (the last 50).
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $orgId): array
    {
        $rows = Catalog::table('workspaces_transfers')
            ->where(fn ($q) => $q->where('from_organization_id', $orgId)->orWhere('to_organization_id', $orgId))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        return array_values($rows->map(fn (object $r): array => $this->present(self::row($r), $orgId))->all());
    }

    /**
     * The target organization's owner accepts.
     *
     * @return array<string, mixed>
     */
    public function accept(string $orgId, string $transferId, string $actorId): array
    {
        $moved = null;
        $result = Catalog::transaction(function () use ($orgId, $transferId, $actorId, &$moved): array {
            $t = $this->pending($transferId, $orgId, 'to');
            $workspace = Workspace::query()->whereKey($t['workspace_id'])->where('organization_id', $t['from_organization_id'])->lockForUpdate()->first();
            if ($workspace === null) {
                throw Problem::conflict('transfer-stale', 'The workspace is no longer in the organization that asked.');
            }
            $this->movable($workspace);
            // the target organization's row: two acceptances at once can't both pass its workspace limit
            Catalog::table('workspaces_organizations')->where('id', $orgId)->lockForUpdate()->first();
            $limit = $this->limits->value(Limit::MaxWorkspacesPerOrganization, $orgId);
            if (Workspace::query()->where('organization_id', $orgId)->count() >= $limit) {
                throw Problem::forbidden('workspace-limit', "This organization can have at most {$limit} workspaces. Contact support to raise the limit.");
            }
            $this->sameShard($workspace, $orgId);

            $workspace->forceFill(['organization_id' => $orgId])->save();
            $kept = [];
            if ($t['memberships'] === 'remove') {
                // one by one: the model closes each person's live channels, which would go on telling them about the new owner's shop
                $removed = WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', '!=', $actorId)->get()
                    ->each(fn (WorkspaceMember $m): ?bool => $m->delete())->pluck('user_id')->all();
                // nor can anyone the previous owners invited join later
                $this->tenant->run($workspace->id, fn (): int => Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]));
            } else {
                $removed = [];
                $kept = WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('user_id')->all();
                foreach ($kept as $userId) {
                    OrganizationMember::query()->firstOrCreate(['organization_id' => $orgId, 'user_id' => $userId], ['role' => OrganizationRole::Member]);
                }
            }
            $me = WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $actorId)->first();
            if ($me === null) {
                WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'user_id' => $actorId, 'role' => WorkspaceRole::Owner]);
            } elseif ($me->role !== WorkspaceRole::Owner) {
                $me->forceFill(['role' => WorkspaceRole::Owner, 'custom_role_id' => null])->save();
            }

            Catalog::table('workspaces_transfers')->where('id', $t['id'])->update(['status' => 'accepted', 'decided_by' => $actorId, 'decided_at' => now()]);
            $this->mirror->workspace($workspace->id);

            $data = ['transfer_id' => $t['id'], 'from_organization_id' => $t['from_organization_id'], 'to_organization_id' => $orgId,
                'memberships' => $t['memberships'], 'kept' => count($kept), 'removed' => count($removed), 'workspace_name' => $workspace->name];
            $this->audit->organization($t['from_organization_id'], 'workspace.transfer_accepted', $actorId, workspaceId: $workspace->id, data: $data);
            $this->audit->organization($orgId, 'workspace.transfer_accepted', $actorId, workspaceId: $workspace->id, data: $data);
            $this->audit->workspace($workspace->id, 'workspace.transferred', $actorId, data: $data);
            $moved = new WorkspaceTransferred($workspace->id, $t['from_organization_id'], $orgId, $t['memberships'], $actorId);

            return $this->one($t['id'], $orgId);
        });
        if ($moved !== null) {
            event($moved); // after the commit: other modules (Developer) act on a move that happened
        }

        return $result;
    }

    /**
     * Declined by the target's owner, or cancelled by the source's.
     *
     * @return array<string, mixed>
     */
    public function close(string $orgId, string $transferId, string $actorId): array
    {
        return Catalog::transaction(function () use ($orgId, $transferId, $actorId): array {
            $t = $this->pending($transferId, $orgId, 'either');
            $status = $t['to_organization_id'] === $orgId ? 'declined' : 'cancelled';
            Catalog::table('workspaces_transfers')->where('id', $t['id'])->update(['status' => $status, 'decided_by' => $actorId, 'decided_at' => now()]);
            $data = ['transfer_id' => $t['id'], 'from_organization_id' => $t['from_organization_id'], 'to_organization_id' => $t['to_organization_id']];
            foreach ([$t['from_organization_id'], $t['to_organization_id']] as $org) {
                $this->audit->organization($org, 'workspace.transfer_'.$status, $actorId, workspaceId: $t['workspace_id'], data: $data);
            }

            return $this->one($t['id'], $orgId);
        });
    }

    /**
     * A pending transfer this organization is part of (`to`: as the target; `either`), locked. 404 for any other.
     *
     * @return Row
     */
    private function pending(string $transferId, string $orgId, string $side): array
    {
        $found = Str::isUuid($transferId) ? Catalog::table('workspaces_transfers')->where('id', $transferId)->lockForUpdate()->first() : null;
        $t = $found === null ? null : self::row($found);
        $mine = $t !== null && ($t['to_organization_id'] === $orgId || ($side === 'either' && $t['from_organization_id'] === $orgId));
        if (! $mine) {
            throw Problem::notFound('transfer-not-found', 'No such transfer for this organization.');
        }
        if ($t['status'] !== 'pending') {
            throw Problem::conflict('transfer-closed', 'This transfer was already answered.');
        }
        if (now()->greaterThanOrEqualTo(Carbon::parse($t['expires_at']))) {
            // shown as expired (present()); the row turns `expired` when the workspace is asked for again
            throw Problem::conflict('transfer-expired', 'This transfer waited more than '.self::EXPIRES_DAYS.' days: ask again.');
        }

        return $t;
    }

    /** Lab workspaces, suspended ones and ones Trik HQ is deleting (#427) stay where they are. */
    private function movable(Workspace $workspace): void
    {
        if ((bool) $workspace->getAttribute('sandbox')) {
            throw Problem::conflict('sandbox-workspace', 'Lab workspaces cannot move to another organization.');
        }
        if ($workspace->getAttribute('suspended_at') !== null) {
            throw Problem::conflict('workspace-suspended', 'A suspended workspace cannot move to another organization: contact Trik support.');
        }
        if (Catalog::table('platform_workspace_deletions')->where('workspace_id', $workspace->id)->whereIn('status', ['requested', 'scheduled'])->exists()) {
            throw Problem::conflict('workspace-deletion-pending', 'This workspace is being deleted: it cannot move to another organization.');
        }
    }

    private function sameShard(Workspace $workspace, string $toOrgId): void
    {
        $shards = Workspace::query()->where('organization_id', $toOrgId)->distinct()->pluck('shard')->map(fn (mixed $s): int => (int) $s)->all();
        if ($shards !== [] && ! in_array((int) $workspace->shard, $shards, true)) {
            throw Problem::conflict('transfer-cross-shard', "The other organization's workspaces are kept on another database: moving this one needs Trik support.");
        }
    }

    /** @return array<string, mixed> */
    private function one(string $id, string $orgId): array
    {
        return $this->present(self::row(Catalog::table('workspaces_transfers')->where('id', $id)->first() ?? throw Problem::notFound()), $orgId);
    }

    /** @return Row */
    private static function row(object $row): array
    {
        $r = (array) $row;
        $str = fn (string $k): ?string => isset($r[$k]) && is_scalar($r[$k]) ? (string) $r[$k] : null;

        return [
            'id' => (string) $str('id'), 'workspace_id' => (string) $str('workspace_id'),
            'from_organization_id' => (string) $str('from_organization_id'), 'to_organization_id' => (string) $str('to_organization_id'),
            'memberships' => (string) $str('memberships'), 'status' => (string) $str('status'),
            'requested_by' => $str('requested_by'), 'decided_by' => $str('decided_by'),
            'expires_at' => (string) $str('expires_at'), 'created_at' => (string) $str('created_at'), 'decided_at' => $str('decided_at'),
        ];
    }

    /**
     * @param  Row  $r
     * @return array<string, mixed>
     */
    private function present(array $r, string $orgId): array
    {
        $status = $r['status'] === 'pending' && now()->greaterThanOrEqualTo(Carbon::parse($r['expires_at'])) ? 'expired' : $r['status'];
        $name = Workspace::query()->whereKey($r['workspace_id'])->value('name');
        $orgs = Catalog::table('workspaces_organizations')->whereIn('id', [$r['from_organization_id'], $r['to_organization_id']])->pluck('name', 'id');

        return [
            'id' => $r['id'],
            'direction' => $r['from_organization_id'] === $orgId ? 'outgoing' : 'incoming',
            'workspace' => ['id' => $r['workspace_id'], 'name' => is_string($name) ? $name : null],
            'from_organization' => ['id' => $r['from_organization_id'], 'name' => $orgs[$r['from_organization_id']] ?? null],
            'to_organization' => ['id' => $r['to_organization_id'], 'name' => $orgs[$r['to_organization_id']] ?? null],
            'memberships' => $r['memberships'],
            'status' => $status,
            'requested_by' => $r['requested_by'],
            'decided_by' => $r['decided_by'],
            'created_at' => self::iso($r['created_at']),
            'expires_at' => self::iso($r['expires_at']),
            'decided_at' => self::iso($r['decided_at']),
        ];
    }

    private static function iso(?string $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->toIso8601String();
    }
}
