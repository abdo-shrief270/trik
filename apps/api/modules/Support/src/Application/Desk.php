<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Application\SupportAccess;
use Modules\Support\Domain\TicketStatus;
use Modules\Support\Infrastructure\Notifications\TicketReplied;
use Modules\Workspaces\Application\WorkspaceDirectory;
use Modules\Workspaces\Application\WorkspaceLocale;
use stdClass;

/**
 * Trik HQ's help desk (D1, D2): the queue, a ticket with its conversation and internal notes, replies, and triage
 * (status, priority, reason, assignee). The seller panel shows account metadata only, never their customers' data.
 */
final class Desk
{
    public const array VIEWS = ['mine', 'unassigned', 'open', 'all'];

    public function __construct(
        private readonly StaffContext $staff,
        private readonly StaffDirectory $staffDirectory,
        private readonly PlatformAudit $audit,
        private readonly SupportAccess $supportAccess,
    ) {}

    /** @return CursorPaginator<int, stdClass> */
    public function queue(string $view, ?string $status, ?string $priority, ?string $q, int $perPage, ?Cursor $cursor): CursorPaginator
    {
        $me = (string) $this->staff->userId();
        /** @var CursorPaginator<int, stdClass> $page */
        $page = Catalog::table('support_tickets as t')->join('users as u', 'u.id', '=', 't.requester_id')->leftJoin('workspaces as w', 'w.id', '=', 't.workspace_id')
            ->leftJoin('users as a', 'a.id', '=', 't.assignee_id')
            ->select('t.*', 'u.name as requester_name', 'u.email as requester_email', 'w.name as workspace_name', 'a.name as assignee_name')
            ->when($view === 'mine', fn ($w) => $w->where('t.assignee_id', $me)->whereIn('t.status', TicketStatus::activeValues()))
            ->when($view === 'unassigned', fn ($w) => $w->whereNull('t.assignee_id')->whereIn('t.status', TicketStatus::activeValues()))
            ->when($view === 'open', fn ($w) => $w->whereIn('t.status', TicketStatus::activeValues()))
            ->when($status !== null, fn ($w) => $w->where('t.status', $status))
            ->when($priority !== null, fn ($w) => $w->where('t.priority', $priority))
            ->when($q !== null && $q !== '', function ($w) use ($q): void {
                $like = '%'.addcslashes((string) $q, '%_\\').'%';
                $w->where(fn ($x) => $x->where('t.subject', 'ilike', $like)->orWhere('u.email', 'ilike', $like)->orWhere('w.name', 'ilike', $like)
                    ->orWhereRaw('t.number::text = ?', [ltrim((string) $q, '#')]));
            })
            ->orderByDesc('t.updated_at')->orderByDesc('t.id')->cursorPaginate($perPage, cursor: $cursor);

        return $page;
    }

    /** @return array{mine: int, unassigned: int, open: int} for the navigation */
    public function counts(): array
    {
        $active = Catalog::table('support_tickets')->whereIn('status', TicketStatus::activeValues());

        return [
            'mine' => (clone $active)->where('assignee_id', $this->staff->userId())->count(),
            'unassigned' => (clone $active)->whereNull('assignee_id')->count(),
            'open' => $active->count(),
        ];
    }

    /** @return array<string, mixed> a row in the queue */
    public function row(stdClass $t): array
    {
        return [
            ...TicketPresenter::ticket($t),
            'requester' => ['name' => (string) $t->requester_name, 'email' => (string) $t->requester_email],
            'workspace_name' => $t->workspace_name !== null ? (string) $t->workspace_name : null,
            'assignee' => $t->assignee_id !== null ? ['id' => (string) $t->assignee_id, 'name' => $t->assignee_name !== null ? (string) $t->assignee_name : null] : null,
            'reason' => $t->reason !== null ? (string) $t->reason : null,
            'waiting_since' => $t->first_response_at === null ? TicketPresenter::iso($t->created_at) : TicketPresenter::iso($t->last_seller_at),
            // how long the seller waited for the first answer (ui-refresh H8, H9); null until someone answers
            'first_reply_seconds' => $t->first_response_at !== null
                ? max(0, (int) Carbon::parse((string) $t->created_at)->diffInSeconds(Carbon::parse((string) $t->first_response_at), true)) : null,
        ];
    }

    /** @return array<string, mixed> the ticket, its conversation and notes, and the seller panel */
    public function show(string $id): array
    {
        $t = $this->ticket($id);
        $context = (array) json_decode((string) $t->context, true);

        return [
            ...$this->row($t),
            'context' => (object) $context,
            'first_response_at' => TicketPresenter::iso($t->first_response_at),
            'events' => TicketPresenter::events($id, staff: true),
            'seller' => $this->seller($t),
        ];
    }

    /** @return array<string, mixed> A reply to the seller, or an internal note (never shown to them). */
    public function post(string $id, string $body, bool $internal): array
    {
        $t = $this->ticket($id);
        if ($t->status === TicketStatus::Closed->value && ! $internal) {
            throw Problem::make(409, 'ticket-closed', 'This ticket is closed.');
        }
        Catalog::transaction(function () use ($t, $body, $internal): void {
            $this->event((string) $t->id, $internal ? 'note' : 'message', $body);
            if (! $internal) {
                Catalog::table('support_tickets')->where('id', $t->id)->update([
                    'status' => in_array($t->status, ['solved', 'closed'], true) ? $t->status : 'waiting',
                    'first_response_at' => $t->first_response_at ?? now(),
                    'assignee_id' => $t->assignee_id ?? $this->staff->userId(), // whoever answers first takes it
                    'updated_at' => now(),
                ]);
                Live::person((string) $t->requester_id, 'support');
                // in the seller's language (#89)
                $requester = Catalog::table('users')->where('id', $t->requester_id)->first(['email', 'name', 'locale']);
                $mail = new TicketReplied((string) $t->id, (int) $t->number, (string) $t->subject);
                $mail->staffName = (string) Catalog::table('users')->where('id', $this->staff->userId())->value('name');
                $mail->repliedAt = now()->toIso8601String();
                $mail->solved = $t->status === TicketStatus::Solved->value;
                if ($t->workspace_id !== null) {
                    $mail->workspace = (string) app(WorkspaceDirectory::class)->name((string) $t->workspace_id);
                    $mail->timezone = app(WorkspaceLocale::class)->timezone((string) $t->workspace_id);
                }
                Notification::route('mail', (string) $requester?->email)
                    ->notify($mail->to((string) ($requester->name ?? ''), (string) ($requester->locale ?? 'ar')));
            }
        });

        return $this->show($id);
    }

    /**
     * Triage: status, priority, reason tag, assignee. Taking a ticket yourself needs `reply`; assigning someone
     * else needs `assign`, and they must be active staff who can reply.
     *
     * @param  array{status?: string, priority?: string, reason?: string|null, assignee_id?: string|null}  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $t = $this->ticket($id);
        if (array_key_exists('assignee_id', $in) && $in['assignee_id'] !== null && $in['assignee_id'] !== $this->staff->userId()) {
            if (! Gate::allows('platform.desk.assign')) {
                throw Problem::forbidden('forbidden', 'Only a support lead or an admin assigns tickets to someone else.');
            }
            $role = $this->staffDirectory->roleOf($in['assignee_id']);
            if ($role === null || ! in_array('platform.desk.reply', $role->grants(), true) && ! in_array('platform.*', $role->grants(), true)) {
                throw Problem::invalid(['assignee_id' => ['Not a staff member who answers tickets.']]);
            }
        }
        Catalog::transaction(function () use ($t, $in): void {
            $changes = ['updated_at' => now()];
            foreach (['status', 'priority', 'reason'] as $k) {
                if (array_key_exists($k, $in) && $in[$k] !== $t->{$k}) {
                    $changes[$k] = $in[$k];
                    $this->event((string) $t->id, $k === 'reason' ? 'status' : $k, null, ['field' => $k, 'from' => $t->{$k}, 'to' => $in[$k]]);
                }
            }
            if (array_key_exists('assignee_id', $in) && $in['assignee_id'] !== $t->assignee_id) {
                $changes['assignee_id'] = $in['assignee_id'];
                $this->event((string) $t->id, 'assignment', null, ['from' => $t->assignee_id, 'to' => $in['assignee_id']]);
            }
            if (($changes['status'] ?? null) === 'solved') {
                $changes['solved_at'] = now();
            }
            Catalog::table('support_tickets')->where('id', $t->id)->update($changes);
            if (isset($changes['status'])) { // what else changes here is the desk's own business
                Live::person((string) $t->requester_id, 'support');
            }
        });
        $this->audit->record('ticket.updated', (string) $this->staff->email(), ['support_ticket', $id], $t->workspace_id !== null ? (string) $t->workspace_id : null, null, null, $in);

        return $this->show($id);
    }

    /**
     * Puts a support access link on the ticket (ui-refresh H9): asks the ticket's workspace for access exactly like
     * the workspace page does (SupportAccess::ask: the seller's grant screen, 48 hours, once, audited on both sides),
     * and notes it on the ticket as a staff-only `access` event (mode, duration, until when; never the link). The link
     * comes back once, to copy into the reply. 409 `ticket-no-workspace` when the ticket names no workspace.
     *
     * @return array{link: string, expires_at: string, ticket: array<string, mixed>}
     */
    public function askAccess(string $id, string $mode, string $duration, ?string $message, ?string $reason): array
    {
        $t = $this->ticket($id);
        if ($t->workspace_id === null) {
            throw Problem::make(409, 'ticket-no-workspace', 'This ticket is not about a workspace.');
        }
        $asked = $this->supportAccess->ask((string) $t->workspace_id, $mode, $duration, $message, $reason ?? "Ticket #{$t->number}");
        Catalog::transaction(function () use ($t, $mode, $duration, $asked): void {
            $this->event((string) $t->id, 'access', null, ['mode' => $mode, 'duration' => $duration, 'expires_at' => $asked['expires_at']]);
            Catalog::table('support_tickets')->where('id', $t->id)->update(['updated_at' => now()]);
        });

        return [...$asked, 'ticket' => $this->show($id)];
    }

    /** @return list<array{id: string, name: string|null}> who can be assigned */
    public function agents(): array
    {
        return array_values(array_map(fn (array $s): array => ['id' => $s['user_id'], 'name' => $s['name'] ?? $s['email']],
            array_filter($this->staffDirectory->active(), fn (array $s): bool => in_array($s['role'], ['owner', 'admin', 'support'], true))));
    }

    /** @return array<string, mixed> account metadata next to the conversation (D2): never customers' data */
    private function seller(stdClass $t): array
    {
        $u = Catalog::table('users')->where('id', $t->requester_id)->first(['id', 'name', 'email', 'email_verified_at', 'two_factor_confirmed_at', 'suspended_at', 'created_at']);
        $w = $t->workspace_id !== null ? Catalog::table('workspaces')->where('id', $t->workspace_id)->first(['id', 'name', 'sandbox', 'suspended_at']) : null;
        $role = $w !== null ? Catalog::table('workspaces_members')->where('workspace_id', $w->id)->where('user_id', $t->requester_id)->value('role') : null;

        return [
            'user' => $u === null ? null : [
                'id' => (string) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email,
                'email_verified' => $u->email_verified_at !== null, 'two_factor' => $u->two_factor_confirmed_at !== null, 'suspended' => $u->suspended_at !== null,
                'since' => TicketPresenter::iso($u->created_at),
            ],
            'workspace' => $w === null ? null : [
                'id' => (string) $w->id, 'name' => (string) $w->name, 'lab' => (bool) $w->sandbox, 'suspended' => $w->suspended_at !== null,
                'role' => $role !== null ? (string) $role : null,
                'support_access' => $this->supportAccess->forStaff((string) $w->id)['active'],
            ],
            'tickets' => Catalog::table('support_tickets')->where('requester_id', $t->requester_id)->count(),
        ];
    }

    private function ticket(string $id): stdClass
    {
        $t = Catalog::table('support_tickets as t')->join('users as u', 'u.id', '=', 't.requester_id')->leftJoin('workspaces as w', 'w.id', '=', 't.workspace_id')
            ->leftJoin('users as a', 'a.id', '=', 't.assignee_id')->where('t.id', $id)
            ->first(['t.*', 'u.name as requester_name', 'u.email as requester_email', 'w.name as workspace_name', 'a.name as assignee_name']);

        return $t ?? throw Problem::notFound();
    }

    /** @param array<string, mixed> $data */
    private function event(string $ticketId, string $kind, ?string $body, array $data = []): void
    {
        Catalog::table('support_ticket_events')->insert([
            'id' => (string) Str::uuid7(), 'ticket_id' => $ticketId, 'kind' => $kind, 'author_type' => 'staff',
            'author_id' => $this->staff->userId(), 'body' => $body !== null ? trim($body) : null, 'data' => json_encode($data), 'created_at' => now(),
        ]);
    }
}
