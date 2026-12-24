<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Workspaces\Application\AuditLog;

/**
 * The supervisor's tools (#277): the live view (each agent's status and load, the queue), and taking over or
 * reassigning a conversation, audited and pushed in real time (`conversation.taken_over` to the agent who had it; the
 * inbox gets `conversation.updated` as for any assignment).
 */
final class Supervision
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AgentRoster $roster,
        private readonly ConversationRouting $conversations,
        private readonly AuditLog $audit,
        private readonly Realtime $realtime,
    ) {}

    /** @return array{agents: list<array<string, mixed>>, queue: array{unassigned: int, oldest_waiting_since: string|null, by_team: list<array{team_id: string|null, unassigned: int}>}} */
    public function live(): array
    {
        $agents = $this->roster->all();
        $waiting = $this->conversations->awaitingByAssignee(array_values(array_map(fn (array $a): string => (string) $a['user_id'], $agents)));
        $rows = array_map(fn (array $a): array => [
            'user_id' => $a['user_id'],
            'name' => $a['name'],
            'role' => $a['role'],
            'status' => $a['status'],
            'last_seen_at' => $a['last_seen_at'],
            'on_shift' => $a['on_shift'],
            'open_conversations' => $a['open_conversations'],
            'effective_capacity' => $a['effective_capacity'],
            'awaiting_reply' => $waiting[$a['user_id']]['count'] ?? 0,
            'oldest_awaiting_since' => $waiting[$a['user_id']]['oldest'] ?? null,
        ], $agents);
        usort($rows, fn (array $x, array $y): int => [$y['awaiting_reply'], $y['open_conversations'], $x['user_id']] <=> [$x['awaiting_reply'], $x['open_conversations'], $y['user_id']]);

        return ['agents' => $rows, 'queue' => $this->conversations->queueSummary()];
    }

    /**
     * The supervisor takes the conversation; the agent who had it is told.
     *
     * @return array{conversation_id: string, assignee_id: string|null, previous_assignee_id: string|null}
     */
    public function takeOver(string $conversationId, string $actorId): array
    {
        return $this->move($conversationId, $actorId, $actorId, 'team.conversation_taken_over');
    }

    /**
     * The supervisor gives the conversation to someone else (or to nobody: back to the queue). With `$expected` (who they
     * saw it with, null for nobody) 409 `assignee-changed` when someone else has it by now.
     *
     * @return array{conversation_id: string, assignee_id: string|null, previous_assignee_id: string|null}
     */
    public function reassign(string $conversationId, ?string $assigneeId, string $actorId, string|false|null $expected = false): array
    {
        return $this->move($conversationId, $assigneeId, $actorId, 'team.conversation_reassigned', $expected);
    }

    /** @return array{conversation_id: string, assignee_id: string|null, previous_assignee_id: string|null} */
    private function move(string $conversationId, ?string $assigneeId, string $actorId, string $action, string|false|null $expected = false): array
    {
        $ws = $this->tenant->require();

        return DB::transaction(function () use ($conversationId, $assigneeId, $actorId, $action, $ws, $expected): array {
            $previous = $this->conversations->reassign($conversationId, $assigneeId, $actorId, $expected) ?? throw Problem::notFound();
            $previousId = $previous['previous_assignee_id'];
            $result = ['conversation_id' => $conversationId, 'assignee_id' => $assigneeId, 'previous_assignee_id' => $previousId];
            DB::afterCommit(function () use ($ws, $action, $actorId, $result, $previousId, $assigneeId): void {
                $this->audit->workspace($ws, $action, $actorId, $previousId, $result);
                if ($previousId !== null && $previousId !== $assigneeId) {
                    $this->realtime->publish([['channel' => Channels::user($previousId), 'data' => [
                        'type' => 'conversation.taken_over', 'workspace_id' => $ws, 'conversation_id' => $result['conversation_id'],
                        'by' => $actorId, 'assignee_id' => $assigneeId,
                    ]]]);
                }
            });

            return $result;
        });
    }
}
