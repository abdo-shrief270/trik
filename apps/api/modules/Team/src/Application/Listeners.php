<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Team\Application\Jobs\AssignConversation;
use Modules\Team\Application\Jobs\RouteConversations;
use Modules\Team\Infrastructure\Models\AssignmentEvent;
use Modules\Team\Infrastructure\Models\TeamSettings;

/** Wires Team to the inbox (both events arrive inside the workspace). */
final class Listeners
{
    /**
     * After a batch of customer messages is committed: one routing job for the batch (and one per new conversation), only when the workspace uses a
     * rule that acts on it (one primary-key read otherwise, and nothing queued).
     */
    public function customersWrote(CustomersWrote $event): void
    {
        if (! TeamSettings::anyRuleActs($event->workspaceId)) {
            return;
        }

        // new and reopened ones may get a welcome message: one job each, in the customer's line (Queue\Turn), so it goes
        // before the answer to their next message. The others stay one job for the batch.
        $open = [];
        foreach ($event->conversations as $wrote) {
            if ($wrote->opened !== null) {
                RouteConversations::dispatch([$wrote]);
            } else {
                $open[] = $wrote;
            }
        }
        if ($open !== []) {
            RouteConversations::dispatch($open);
        }
    }

    /**
     * The assignment timeline, in the transaction that changed the conversation. A conversation a person moves to a
     * team without assigning anyone goes through that team's assignment.
     */
    public function conversationAssigned(ConversationAssigned $event): void
    {
        AssignmentEvent::query()->create([
            'conversation_id' => $event->conversationId,
            'assignee_id' => $event->assigneeId,
            'previous_assignee_id' => $event->previousAssigneeId,
            'team_id' => $event->teamId,
            'previous_team_id' => $event->previousTeamId,
            'source' => $event->source,
            'reason' => $event->reason,
            'actor_id' => $event->actorId,
        ]);

        if ($event->source === 'person' && $event->teamId !== null && $event->teamId !== $event->previousTeamId && $event->assigneeId === null) {
            AssignConversation::dispatch($event->conversationId, 'team')->afterCommit();
        }
    }
}
