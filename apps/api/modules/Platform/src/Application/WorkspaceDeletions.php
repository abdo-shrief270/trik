<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Notification;
use Modules\Platform\Domain\DeletionStatus;
use Modules\Platform\Infrastructure\Models\WorkspaceDeletion;
use Modules\Platform\Infrastructure\Notifications\WorkspaceDeletionNotice;
use Modules\Workspaces\Application\DeleteWorkspace;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Application\WorkspaceSuspensions;

/**
 * Deleting a workspace (#427, ADR 0013 §5): four eyes and a delay.
 *
 * 1. A staff member with `platform.deletions.request` asks, with a reason and the workspace's name typed back.
 *    Trik's owners are emailed.
 * 2. Another staff member with `platform.deletions.approve` (owners only) approves. Nobody approves their own request.
 *    The workspace is suspended at once (nothing is sent from it), its owners are told the date, and it runs 24 hours later.
 * 3. Anyone with either permission can cancel until then. The suspension is lifted unless it was already suspended.
 * 4. `platform:run-deletions` deletes it (Workspaces\DeleteWorkspace): the data leaves the live systems, and the
 *    encrypted backups age it out (privacy policy: about 5 weeks).
 *
 * Every step is audited. The request row outlives the workspace as the record that it was deleted.
 */
final class WorkspaceDeletions
{
    public const int DELAY_HOURS = 24;

    public function __construct(
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly WorkspaceDirectory $workspaces,
        private readonly WorkspaceSuspensions $suspensions,
        private readonly DeleteWorkspace $delete,
        private readonly StaffDirectory $staffDirectory,
    ) {}

    public function request(string $workspaceId, string $reason, string $confirmName): WorkspaceDeletion
    {
        $ws = $this->workspaces->find($workspaceId) ?? throw Problem::notFound();
        if (trim($confirmName) !== $ws['name']) {
            throw Problem::invalid(['confirm_name' => ['Type the workspace\'s name exactly to confirm.']]);
        }
        if ($this->open($workspaceId) !== null) {
            throw Problem::make(409, 'deletion-open', 'This workspace already has a deletion request.');
        }

        $deletion = Catalog::transaction(function () use ($workspaceId, $ws, $reason): WorkspaceDeletion {
            $d = WorkspaceDeletion::query()->create([
                'workspace_id' => $workspaceId, 'workspace_name' => $ws['name'], 'status' => DeletionStatus::Requested,
                'reason' => mb_substr($reason, 0, 500), 'requested_by' => (string) $this->staff->userId(),
                'requested_by_email' => (string) $this->staff->email(), 'requested_at' => now(),
            ]);
            $this->record('workspace.deletion_requested', $d, $reason);

            return $d;
        });
        $this->tellOwners('requested', $deletion, $reason);

        return $deletion;
    }

    public function approve(string $id): WorkspaceDeletion
    {
        return Catalog::transaction(function () use ($id): WorkspaceDeletion {
            $d = $this->lock($id);
            if ($d->status !== DeletionStatus::Requested) {
                throw Problem::make(409, 'deletion-not-pending', 'Only a request waiting for approval can be approved.');
            }
            if ($d->requested_by === $this->staff->userId()) {
                throw Problem::make(409, 'four-eyes', 'Another staff member has to approve your own request.');
            }

            $state = $this->suspensions->state($d->workspace_id);
            $d->forceFill([
                'status' => DeletionStatus::Scheduled, 'approved_by' => $this->staff->userId(), 'approved_by_email' => $this->staff->email(),
                'approved_at' => now(), 'run_after' => now()->addHours(self::DELAY_HOURS),
                'was_suspended' => $state['suspended_at'] !== null, 'notify' => $this->ownerEmails($d->workspace_id),
            ])->save();
            if ($state['suspended_at'] === null) {
                $this->suspensions->suspend($d->workspace_id, 'Scheduled for deletion');
            }
            $this->record('workspace.deletion_approved', $d, null, ['run_after' => $d->run_after?->toIso8601String()]);

            $this->tellSeller('scheduled', $d);
            $this->tellOwners('scheduled', $d);

            return $d;
        });
    }

    public function cancel(string $id, string $reason): WorkspaceDeletion
    {
        return Catalog::transaction(function () use ($id, $reason): WorkspaceDeletion {
            $d = $this->lock($id);
            if (! $d->status->open()) {
                throw Problem::make(409, 'deletion-not-pending', 'This deletion is no longer pending.');
            }
            $wasScheduled = $d->status === DeletionStatus::Scheduled;
            $d->forceFill([
                'status' => DeletionStatus::Cancelled, 'cancelled_by_email' => $this->staff->email(),
                'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 500),
            ])->save();
            if ($wasScheduled && ! $d->was_suspended) {
                $this->suspensions->reactivate($d->workspace_id);
            }
            $this->record('workspace.deletion_cancelled', $d, $reason);

            if ($wasScheduled) {
                $this->tellSeller('cancelled', $d);
            }
            $this->tellOwners('cancelled', $d, $reason);

            return $d;
        });
    }

    /**
     * Deletes every workspace whose 24 hours are up. One at a time, each in its own transaction, so one failure
     * doesn't hold up the rest (it is retried on the next run). Returns how many were deleted.
     */
    public function runDue(): int
    {
        $ids = WorkspaceDeletion::query()->where('status', DeletionStatus::Scheduled)->where('run_after', '<=', now())
            ->orderBy('run_after')->limit(20)->pluck('id');

        $done = 0;
        foreach ($ids as $id) {
            $done += (int) Catalog::transaction(function () use ($id): bool {
                $d = WorkspaceDeletion::query()->whereKey($id)->lockForUpdate()->first();
                if ($d === null || $d->status !== DeletionStatus::Scheduled || $d->run_after === null || $d->run_after->isFuture()) {
                    return false; // cancelled or taken by another runner meanwhile
                }
                $existed = $this->delete->handle($d->workspace_id);
                $d->forceFill(['status' => DeletionStatus::Done, 'done_at' => now()])->save();
                $this->audit->record('workspace.deleted', 'system', ['workspace', $d->workspace_id], $d->workspace_id, null, $d->reason,
                    ['deletion' => $d->id, 'requested_by' => $d->requested_by_email, 'approved_by' => $d->approved_by_email, 'existed' => $existed]);
                $this->tellSeller('deleted', $d);
                $this->tellOwners('deleted', $d);

                return true;
            });
        }

        return $done;
    }

    public function open(string $workspaceId): ?WorkspaceDeletion
    {
        return WorkspaceDeletion::query()->where('workspace_id', $workspaceId)
            ->whereIn('status', [DeletionStatus::Requested, DeletionStatus::Scheduled])->first();
    }

    /**
     * What deleting the workspace removes (ui-refresh H10), counted now: members from the catalog, the rest from
     * admin_deletion_impact() on its shard. Only while the request is open (the workspace still exists): 409
     * `deletion-closed` otherwise. Invoices are counted too: they are kept as the law asks (privacy policy).
     *
     * @return array<string, int>
     */
    public function impact(string $id): array
    {
        $d = WorkspaceDeletion::query()->find($id) ?? throw Problem::notFound();
        if (! in_array($d->status, [DeletionStatus::Requested, DeletionStatus::Scheduled], true) || ! $this->workspaces->exists($d->workspace_id)) {
            throw Problem::make(409, 'deletion-closed', 'This deletion request is no longer open.');
        }
        $counts = (array) json_decode((string) app(ShardDirectory::class)->connection($d->workspace_id)
            ->selectOne('select admin_deletion_impact(?) as d', [$d->workspace_id])?->d, true);

        return [
            'members' => Catalog::table('workspaces_members')->where('workspace_id', $d->workspace_id)->count(),
            ...array_map(fn (mixed $v): int => (int) $v, $counts),
        ];
    }

    /** @return CursorPaginator<int, WorkspaceDeletion> */
    public function list(?string $status, int $perPage, ?Cursor $cursor = null): CursorPaginator
    {
        return WorkspaceDeletion::query()
            ->when($status === 'open', fn ($q) => $q->whereIn('status', [DeletionStatus::Requested, DeletionStatus::Scheduled]))
            ->when($status !== null && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->orderByDesc('requested_at')->orderByDesc('id')->cursorPaginate($perPage, cursor: $cursor);
    }

    /** @return array<string, mixed> */
    public function present(WorkspaceDeletion $d): array
    {
        return [
            'id' => $d->id, 'workspace_id' => $d->workspace_id, 'workspace_name' => $d->workspace_name, 'status' => $d->status->value,
            'reason' => $d->reason, 'requested_by' => $d->requested_by_email, 'requested_at' => $d->requested_at->toIso8601String(),
            'approved_by' => $d->approved_by_email, 'approved_at' => $d->approved_at?->toIso8601String(), 'run_after' => $d->run_after?->toIso8601String(),
            'cancelled_by' => $d->cancelled_by_email, 'cancelled_at' => $d->cancelled_at?->toIso8601String(), 'cancel_reason' => $d->cancel_reason,
            'done_at' => $d->done_at?->toIso8601String(),
            'yours' => $d->requested_by === $this->staff->userId(),
        ];
    }

    private function lock(string $id): WorkspaceDeletion
    {
        return WorkspaceDeletion::query()->whereKey($id)->lockForUpdate()->first() ?? throw Problem::notFound();
    }

    /** @return list<string> the workspace's owners, read before it is gone */
    private function ownerEmails(string $workspaceId): array
    {
        return array_values(Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $workspaceId)->where('m.role', 'owner')->pluck('u.email')->map(fn ($e): string => (string) $e)->all());
    }

    /** @param 'scheduled'|'cancelled'|'deleted' $kind */
    private function tellSeller(string $kind, WorkspaceDeletion $d): void
    {
        foreach (app(MailRecipients::class)->of($d->workspace_id, $d->notify) as $to) { // one email each: owners never see each other's address
            Notification::route('mail', $to->email)->notify((new WorkspaceDeletionNotice($kind, $d->workspace_name, runAfter: $d->run_after?->toIso8601String()))->to($to->name, $to->locale));
        }
    }

    /**
     * Trik's owner staff (ADR 0013 §8), except whoever did this step.
     *
     * @param  'requested'|'scheduled'|'cancelled'|'deleted'  $kind
     */
    private function tellOwners(string $kind, WorkspaceDeletion $d, ?string $reason = null): void
    {
        $actor = $this->staff->email() ?? 'Trik';
        foreach ($this->staffDirectory->ownerRecipients($this->staff->userId()) as $to) {
            Notification::route('mail', $to->email)->notify((new WorkspaceDeletionNotice(
                $kind, $d->workspace_name, staff: true, runAfter: $d->run_after?->toIso8601String(), reason: $reason ?? $d->reason, actor: $actor,
            ))->to($to->name, $to->locale));
        }
    }

    /** @param array<string, mixed> $data */
    private function record(string $action, WorkspaceDeletion $d, ?string $reason, array $data = []): void
    {
        $this->audit->record($action, (string) $this->staff->email(), ['workspace_deletion', $d->id], $d->workspace_id, null,
            $reason ?? $d->reason, ['workspace_name' => $d->workspace_name, ...$data]);
    }
}
