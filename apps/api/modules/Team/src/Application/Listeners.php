<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Team\Application\Jobs\AssignConversation;
use Modules\Team\Application\Jobs\RouteConversations;
use Modules\Team\Infrastructure\Models\AssignmentEvent;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamSettings;

/** Wires Team to the inbox (both events arrive inside the workspace). */
final class Listeners
{
    /**
     * After a batch of customer messages is committed: one routing job for the batch, only when the workspace uses a
     * rule that acts on it (one primary-key read otherwise, and nothing queued).
     */
    public function customersWrote(CustomersWrote $event): void
    {
        $settings = TeamSettings::query()->first();
        $acts = $settings?->acts() ?? false;
        if (! $acts && ! Team::query()->whereNotNull('assignment_strategy')->where('assignment_strategy', '<>', 'off')->exists()) {
            return;
        }

        RouteConversations::dispatch($event->conversations);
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
