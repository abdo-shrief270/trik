<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Realtime\Realtime;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Infrastructure\Models\Conversation;

/**
 * What Team needs from conversations (active workspace only): the automatic assignment (#58), the response clock
 * (#231) and the open load per agent (#86). Writes go through ManageConversation, so the badges, the real-time update
 * and the assignment timeline follow.
 */
final class ConversationRouting
{
    public function __construct(private readonly ManageConversation $manage, private readonly Realtime $realtime) {}

    /** @return array{id: string, contact_id: string|null, status: string, assignee_id: string|null, team_id: string|null, assignment_source: string|null, awaiting_since: Carbon|null, first_reply_at: Carbon|null, response_due_at: Carbon|null}|null */
    public function find(string $conversationId): ?array
    {
        $c = Conversation::query()->find($conversationId);

        return $c === null ? null : [
            'id' => $c->id,
            'contact_id' => $c->contact_id,
            'status' => $c->status->value,
            'assignee_id' => $c->assignee_id,
            'team_id' => $c->team_id,
            'assignment_source' => $c->assignment_source,
            'awaiting_since' => $c->awaiting_since,
            'first_reply_at' => $c->first_reply_at,
            'response_due_at' => $c->response_due_at,
        ];
    }

    /**
     * Give an open, unassigned conversation to an agent. Call inside the caller's transaction (it holds the
     * workspace's assignment lock). False when someone got there first (a person took it, it closed).
     */
    public function assign(string $conversationId, string $userId, string $reason): bool
    {
        $c = Conversation::query()->whereKey($conversationId)->lockForUpdate()->first();
        if ($c === null || $c->status !== ConversationStatus::Open || $c->assignee_id !== null) {
            return false;
        }
        $this->manage->save($c, ['assignee_id' => $userId, 'assignment_source' => 'auto'], null, 'auto', $reason);

        return true;
    }

    /**
     * Moves an open conversation nobody routed yet (no team, no agent) to a team, automatically (branches, #291), before
     * the assignment runs. Call inside the workspace. False when it already has a team or an agent, or isn't open.
     */
    public function routeToTeam(string $conversationId, string $teamId, string $reason): bool
    {
        return DB::transaction(function () use ($conversationId, $teamId, $reason): bool {
            $c = Conversation::query()->whereKey($conversationId)->lockForUpdate()->first();
            if ($c === null || $c->status !== ConversationStatus::Open || $c->assignee_id !== null || $c->team_id !== null) {
                return false;
            }
            $this->manage->save($c, ['team_id' => $teamId], null, 'auto', $reason);

            return true;
        });
    }

    /**
     * The queue (#544): open, unassigned conversations that aren't snoozed, the longest wait first (`awaiting_since`,
     * else the last message), for the backlog sweep. Only the queues asked for: those without a team when
     * `$withoutTeam`, and those of `$teamIds`. Read on the primary (the caller holds the assignment lock).
     *
     * @param  list<string>  $teamIds
     * @return list<array{id: string, team_id: string|null}>
     */
    public function backlog(int $limit, bool $withoutTeam = true, array $teamIds = []): array
    {
        if (! $withoutTeam && $teamIds === []) {
            return [];
        }
        $rows = Conversation::query()->whereNull('assignee_id')->where('status', ConversationStatus::Open->value)
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->where(function ($q) use ($withoutTeam, $teamIds): void {
                if ($withoutTeam) {
                    $q->whereNull('team_id');
                }
                if ($teamIds !== []) {
                    $q->orWhereIn('team_id', $teamIds);
                }
            })
            ->orderByRaw('coalesce(awaiting_since, last_message_at), id')->limit(max(1, $limit))
            ->useWritePdo()->get(['id', 'team_id']);

        return array_values($rows->map(fn (Conversation $c): array => ['id' => $c->id, 'team_id' => $c->team_id])->all());
    }

    /**
     * Take an agent's open conversations back to the queue (they went offline). A person's choice stays unless
     * `$includeManual`. Returns the conversations released.
     *
     * @return list<string>
     */
    public function release(string $userId, bool $includeManual, int $limit = 200): array
    {
        $released = [];
        $conversations = Conversation::query()
            ->where('assignee_id', $userId)
            ->where('status', ConversationStatus::Open->value)
            ->when(! $includeManual, fn ($q) => $q->where('assignment_source', 'auto'))
            ->orderBy('last_message_at')
            ->limit($limit)
            ->get();
        foreach ($conversations as $c) {
            $this->manage->save($c, ['assignee_id' => null, 'assignment_source' => null], null, 'auto', 'agent_offline');
            $released[] = $c->id;
        }

        return $released;
    }

    /**
     * Open conversations assigned to each person (the badge counters: one index lookup).
     *
     * @param  list<string>  $userIds
     * @return array<string, int>
     */
    public function openLoad(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $out = array_fill_keys($userIds, 0);
        foreach (DB::table('inbox_badge_counts')->whereIn('user_id', $userIds)->get(['user_id', 'assigned']) as $row) {
            $out[(string) $row->user_id] = (int) $row->assigned;
        }

        return $out;
    }

    /** The due time of the current wait, unless the wait changed meanwhile (a person answered, the customer wrote). */
    public function setResponseDue(string $conversationId, DateTimeInterface $awaitingSince, DateTimeInterface $dueAt): bool
    {
        // in UTC: the query builder writes dates without their offset
        $updated = Conversation::query()
            ->whereKey($conversationId)
            ->where('awaiting_since', Carbon::instance($awaitingSince)->utc())
            ->whereNull('response_due_at')
            ->update(['response_due_at' => Carbon::instance($dueAt)->utc(), 'updated_at' => now()]);

        return $updated > 0;
    }

    /**
     * Mark the waits whose target passed (the scheduler, inside the workspace) and tell the inbox.
     *
     * @param  list<string>  $conversationIds
     * @return list<array{id: string, due_at: string}> the waits marked now
     */
    public function markOverdue(array $conversationIds, string $workspaceId): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            update inbox_conversations set response_breached_at = ?::timestamptz
            where id = any(?::uuid[]) and status = 'open' and awaiting_since is not null
              and response_due_at <= ?::timestamptz and response_breached_at is null
            returning id, assignee_id, team_id, response_due_at
            SQL, [$now = now()->toIso8601String(), '{'.implode(',', $conversationIds).'}', $now]);

        $messages = [];
        $marked = [];
        foreach ($rows as $row) {
            /** @var array{id: string, assignee_id: string|null, team_id: string|null, response_due_at: string} $r */
            $r = (array) $row;
            $messages[] = [
                'channel' => Channels::inbox($workspaceId),
                'data' => [
                    'type' => 'conversation.response_overdue',
                    'id' => $r['id'],
                    'assignee_id' => $r['assignee_id'],
                    'team_id' => $r['team_id'],
                    'due_at' => Carbon::parse($r['response_due_at'])->utc()->toIso8601String(),
                ],
            ];
            $marked[] = ['id' => $r['id'], 'due_at' => $messages[array_key_last($messages)]['data']['due_at']];
        }
        if ($messages !== []) {
            DB::afterCommit(fn () => $this->realtime->publish($messages));
        }

        return $marked;
    }

    /**
     * Response times for reports (#231): open conversations overdue now, and the average first response (from the
     * conversation's start to a person's first reply) of conversations started in the period.
     *
     * @return array{overdue_now: int, first_response: array{count: int, average_seconds: int|null}}
     */
    public function responseStats(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $overdue = Conversation::query()->where('status', 'open')->whereNotNull('awaiting_since')->where('response_due_at', '<=', now())->count();
        $first = Conversation::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('first_reply_at')
            ->selectRaw('count(*) as n, avg(extract(epoch from first_reply_at - created_at)) as avg_s')
            ->first();
        $n = (int) ($first?->getAttribute('n') ?? 0);
        $avg = $first?->getAttribute('avg_s');

        return [
            'overdue_now' => $overdue,
            'first_response' => ['count' => $n, 'average_seconds' => $n > 0 && is_numeric($avg) ? (int) round((float) $avg) : null],
        ];
    }

    /**
     * The inbox now, for the dashboard (#140): open conversations, open ones with unread messages, and waits past their
     * response target. One query.
     *
     * @return array{open_conversations: int, unread_conversations: int, overdue_conversations: int}
     */
    public function nowCounts(): array
    {
        $row = Conversation::query()->where('status', 'open')->selectRaw(
            'count(*) as open, count(*) filter (where unread_count > 0) as unread, count(*) filter (where awaiting_since is not null and response_due_at <= now()) as overdue'
        )->first();

        return [
            'open_conversations' => (int) ($row?->getAttribute('open') ?? 0),
            'unread_conversations' => (int) ($row?->getAttribute('unread') ?? 0),
            'overdue_conversations' => (int) ($row?->getAttribute('overdue') ?? 0),
        ];
    }

    /**
     * Conversations started in [from, to), and of them how many got a person's first reply and how fast on average
     * (#140). One query.
     *
     * @return array{started: int, first_responses: int, first_response_avg_seconds: int|null}
     */
    public function periodStats(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $row = Conversation::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->selectRaw(
            'count(*) as started, count(*) filter (where first_reply_at is not null) as answered,'
            .' avg(extract(epoch from first_reply_at - created_at)) filter (where first_reply_at is not null) as avg_s'
        )->first();
        $answered = (int) ($row?->getAttribute('answered') ?? 0);
        $avg = $row?->getAttribute('avg_s');

        return [
            'started' => (int) ($row?->getAttribute('started') ?? 0),
            'first_responses' => $answered,
            'first_response_avg_seconds' => $answered > 0 && is_numeric($avg) ? (int) round((float) $avg) : null,
        ];
    }

    /**
     * Per assignee (#143): conversations that got their first reply in [from, to) and the median time to it (from the
     * conversation's start), and conversations closed in the period and the median time to close. Two queries.
     *
     * @return array<string, array{first_responses: int, first_response_median_seconds: int|null, resolved: int, resolution_median_seconds: int|null}>
     */
    public function agentStats(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $out = [];
        $blank = ['first_responses' => 0, 'first_response_median_seconds' => null, 'resolved' => 0, 'resolution_median_seconds' => null];
        $first = Conversation::query()->whereNotNull('assignee_id')->where('first_reply_at', '>=', $from)->where('first_reply_at', '<', $to)
            ->groupBy('assignee_id')->selectRaw('assignee_id, count(*) as n, percentile_cont(0.5) within group (order by extract(epoch from first_reply_at - created_at)) as med')
            ->get();
        foreach ($first as $r) {
            $id = (string) $r->getAttribute('assignee_id');
            $med = $r->getAttribute('med');
            $out[$id] = [...$blank, 'first_responses' => (int) $r->getAttribute('n'), 'first_response_median_seconds' => is_numeric($med) ? (int) round((float) $med) : null];
        }
        $closed = Conversation::query()->whereNotNull('assignee_id')->where('closed_at', '>=', $from)->where('closed_at', '<', $to)
            ->groupBy('assignee_id')->selectRaw('assignee_id, count(*) as n, percentile_cont(0.5) within group (order by extract(epoch from closed_at - created_at)) as med')
            ->get();
        foreach ($closed as $r) {
            $id = (string) $r->getAttribute('assignee_id');
            $med = $r->getAttribute('med');
            $out[$id] = [...($out[$id] ?? $blank), 'resolved' => (int) $r->getAttribute('n'), 'resolution_median_seconds' => is_numeric($med) ? (int) round((float) $med) : null];
        }

        return $out;
    }

    /**
     * Open conversations waiting for a reply per assignee (#277, the supervisor's live view): how many and since when
     * the oldest has waited. One query.
     *
     * @param  list<string>  $userIds
     * @return array<string, array{count: int, oldest: string|null}>
     */
    public function awaitingByAssignee(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $out = [];
        $rows = Conversation::query()->whereIn('assignee_id', $userIds)->where('status', ConversationStatus::Open->value)->whereNotNull('awaiting_since')
            ->groupBy('assignee_id')->selectRaw('assignee_id, count(*) as n, min(awaiting_since) as oldest')->get();
        foreach ($rows as $r) {
            $oldest = $r->getAttribute('oldest');
            $out[(string) $r->getAttribute('assignee_id')] = ['count' => (int) $r->getAttribute('n'), 'oldest' => $oldest === null ? null : Carbon::parse($oldest)->utc()->toIso8601String()];
        }

        return $out;
    }

    /**
     * The queue now (#277): open, unassigned, not snoozed conversations, in all and per team, and the oldest wait.
     *
     * @return array{unassigned: int, oldest_waiting_since: string|null, by_team: list<array{team_id: string|null, unassigned: int}>}
     */
    public function queueSummary(): array
    {
        $rows = Conversation::query()->whereNull('assignee_id')->where('status', ConversationStatus::Open->value)
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->groupBy('team_id')->selectRaw('team_id, count(*) as n, min(coalesce(awaiting_since, last_message_at)) as oldest')->get();
        $total = 0;
        $oldest = null;
        $byTeam = [];
        foreach ($rows as $r) {
            $total += (int) $r->getAttribute('n');
            $o = $r->getAttribute('oldest');
            if ($o !== null && ($oldest === null || Carbon::parse($o)->lt($oldest))) {
                $oldest = Carbon::parse($o);
            }
            $team = $r->getAttribute('team_id');
            $byTeam[] = ['team_id' => $team === null ? null : (string) $team, 'unassigned' => (int) $r->getAttribute('n')];
        }

        return ['unassigned' => $total, 'oldest_waiting_since' => $oldest?->utc()->toIso8601String(), 'by_team' => $byTeam];
    }

    /**
     * A supervisor moves a conversation (#277): to themselves (take over), to a teammate who can see conversations, or
     * to nobody. As an assignment by a person with `inbox.conversations.assign` (recorded, `conversation.updated`).
     * Null when there is no such conversation in the workspace.
     *
     * @param  string|false|null  $expected  who the supervisor saw it with (null: nobody); false: not checked
     * @return array{previous_assignee_id: string|null}|null
     */
    public function reassign(string $conversationId, ?string $assigneeId, string $actorId, string|false|null $expected = false): ?array
    {
        $c = Str::isUuid($conversationId) ? Conversation::query()->whereKey($conversationId)->lockForUpdate()->first() : null;
        if ($c === null) {
            return null;
        }
        $previous = $c->assignee_id;
        ManageConversation::assertAssignee($c, $expected);
        $this->manage->assign($c, $assigneeId, $actorId, true);

        return ['previous_assignee_id' => $previous];
    }
}
