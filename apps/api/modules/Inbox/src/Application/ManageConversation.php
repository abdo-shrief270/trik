<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Events\EventPublisher;
use App\Support\Events\IntegrationEvent;
use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Application\WebchatVisitors;
use Modules\Channels\Domain\Channel;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Domain\Priority;
use Modules\Inbox\Infrastructure\Models\Conversation;

/** Status, assignment, read state, priority, tags and snooze of a conversation. */
final class ManageConversation
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly Realtime $realtime,
        private readonly BadgeCounts $badges,
        private readonly Dispatcher $events,
        private readonly TeamDirectory $teams,
        private readonly ConversationTags $tags,
        private readonly WebchatVisitors $visitors,
    ) {}

    /**
     * Somebody else picked the conversation up after the caller looked (`expected_user_id`): nothing is assigned over
     * them. Call with the conversation's row locked.
     *
     * @param  string|false|null  $expected  who the caller saw it with (null: nobody); false: not checked
     *
     * @throws Problem 409 assignee-changed
     */
    public static function assertAssignee(Conversation $conversation, string|false|null $expected): void
    {
        if ($expected !== false && $expected !== $conversation->assignee_id) {
            throw Problem::make(409, 'assignee-changed', 'Someone else has this conversation now. Look again before you reassign it.',
                ['current' => ['assignee_id' => $conversation->assignee_id]]);
        }
    }

    /**
     * Assigning someone else (or taking a conversation from someone) needs inbox.conversations.assign;
     * anyone who can reply may take an unassigned conversation or let go of their own.
     */
    public function assign(Conversation $conversation, ?string $assigneeId, string $actorId, bool $actorCanAssign): Conversation
    {
        $selfService = ($assigneeId === $actorId && $conversation->assignee_id === null)
            || ($assigneeId === null && $conversation->assignee_id === $actorId);

        if (! $actorCanAssign && ! $selfService) {
            throw Problem::forbidden('cannot-assign', 'You can take unassigned conversations and let go of your own. Assigning others needs the "assign conversations" permission.');
        }

        if ($assigneeId !== null && $assigneeId !== $conversation->assignee_id) {
            $access = $this->permissions->access($this->tenant->require(), $assigneeId);

            if ($access === null || ! $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                throw Problem::unprocessable('assignee-cannot-view', 'That person is not on this workspace\'s team or cannot see conversations.');
            }
        }

        return $this->save($conversation, ['assignee_id' => $assigneeId, 'assignment_source' => $assigneeId === null ? null : 'person'], $actorId);
    }

    /**
     * The public API's assign (#284): a key with `conversations:write` assigns like a member holding
     * inbox.conversations.assign, to a teammate who can see conversations (or to nobody). Recorded as a person's
     * assignment without an actor, with the reason `api`.
     */
    public function assignForApi(Conversation $conversation, ?string $assigneeId): Conversation
    {
        if ($assigneeId !== null && $assigneeId !== $conversation->assignee_id) {
            $access = $this->permissions->access($this->tenant->require(), $assigneeId);
            if ($access === null || ! $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                throw Problem::unprocessable('assignee-cannot-view', 'That person is not on this workspace\'s team or cannot see conversations.');
            }
        }

        return $this->save($conversation, ['assignee_id' => $assigneeId, 'assignment_source' => $assigneeId === null ? null : 'person'], null, 'person', 'api');
    }

    /**
     * Move a conversation to a team's queue, or out of every team (#84). Changing the team of someone else's
     * conversation is assigning: it needs inbox.conversations.assign, like assigning a person.
     */
    public function setTeam(Conversation $conversation, ?string $teamId, string $actorId, bool $actorCanAssign): Conversation
    {
        if ($teamId === $conversation->team_id) {
            return $conversation;
        }
        if (! $actorCanAssign && $conversation->assignee_id !== null && $conversation->assignee_id !== $actorId) {
            throw Problem::forbidden('cannot-assign', 'Moving someone else\'s conversation to another team needs the "assign conversations" permission.');
        }
        if ($teamId !== null && ! $this->teams->exists($teamId)) {
            throw Problem::invalid(['team_id' => ['No such team in this workspace.']]);
        }

        return $this->save($conversation, ['team_id' => $teamId], $actorId);
    }

    /** Closing also ends a snooze: a closed conversation leaves the open list anyway. */
    public function setStatus(Conversation $conversation, ConversationStatus $status, string $source = 'person'): Conversation
    {
        $closing = $status === ConversationStatus::Closed;

        return $this->save($conversation, [
            'status' => $status,
            'closed_at' => $closing ? ($conversation->closed_at ?? now()) : null,
            // a closed conversation waits for nobody (#231) and ends a snooze; the customer writing again starts a new wait
            ...($closing ? ['snoozed_until' => null, 'snoozed_by' => null, 'awaiting_since' => null, 'response_due_at' => null, 'response_breached_at' => null] : []),
        ], null, $source);
    }

    public function markRead(Conversation $conversation): Conversation
    {
        if ($conversation->unread_count === 0) {
            return $conversation;
        }
        $conversation = $this->save($conversation, ['unread_count' => 0]);
        if ($conversation->channel === Channel::Webchat->value && $conversation->identity_id !== null) {
            $this->visitors->seen($conversation->identity_id); // the visitor's "Seen" (A15)
        }

        return $conversation;
    }

    public function setPriority(Conversation $conversation, Priority $priority): Conversation
    {
        return $this->save($conversation, ['priority' => $priority]);
    }

    /** @param list<string> $tagIds */
    public function setTags(Conversation $conversation, array $tagIds): Conversation
    {
        return DB::transaction(fn (): Conversation => $this->tags->replace($conversation->id, $this->tags->known($tagIds))
            ? $this->touched($conversation) : $conversation);
    }

    /**
     * @param  list<string>  $tagIds  known tags
     * @param  string|null  $origin  `automation` for an automation's step
     */
    public function addTags(Conversation $conversation, array $tagIds, ?string $origin = null): bool
    {
        return DB::transaction(function () use ($conversation, $tagIds, $origin): bool {
            if (! $this->tags->add($conversation->id, $tagIds, $origin)) {
                return false;
            }
            $this->touched($conversation);

            return true;
        });
    }

    /** @param list<string> $tagIds */
    public function removeTags(Conversation $conversation, array $tagIds): bool
    {
        return DB::transaction(function () use ($conversation, $tagIds): bool {
            if (! $this->tags->remove($conversation->id, $tagIds)) {
                return false;
            }
            $this->touched($conversation);

            return true;
        });
    }

    public function snooze(Conversation $conversation, DateTimeInterface $until, string $actorId): Conversation
    {
        if ($conversation->status === ConversationStatus::Closed) {
            throw Problem::conflict('conversation-closed', 'A closed conversation can\'t be snoozed. Reopen it first.');
        }

        // in UTC: timestamps are written without their offset
        return $this->save($conversation, ['snoozed_until' => Carbon::instance($until)->utc(), 'snoozed_by' => $actorId]);
    }

    public function unsnooze(Conversation $conversation): Conversation
    {
        return $this->save($conversation, ['snoozed_until' => null, 'snoozed_by' => null]);
    }

    /**
     * The real-time notice for a conversation (small on purpose: clients refetch it).
     *
     * @return array{channel: string, data: array<string, mixed>}
     */
    public static function event(Conversation $conversation): array
    {
        return [
            'channel' => Channels::inbox($conversation->workspace_id),
            'data' => [
                'type' => 'conversation.updated',
                'id' => $conversation->id,
                'status' => $conversation->status->value,
                'assignee_id' => $conversation->assignee_id,
                'unread_count' => $conversation->unread_count,
                'last_message_at' => $conversation->last_message_at->toIso8601String(),
                'priority' => $conversation->priority->value,
                'snoozed_until' => $conversation->snoozed_until?->toIso8601String(),
                'team_id' => $conversation->team_id,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  string  $source  `person` or `auto` (the automatic assignment, ConversationRouting)
     */
    public function save(Conversation $conversation, array $changes, ?string $actorId = null, string $source = 'person', ?string $reason = null): Conversation
    {
        $conversation->fill($changes);

        if (! $conversation->isDirty()) {
            return $conversation;
        }

        DB::transaction(function () use ($conversation, $actorId, $source, $reason): void {
            $assigned = $conversation->isDirty(['assignee_id', 'team_id']);
            $statusChanged = $conversation->isDirty('status');
            $before = ['assignee_id' => $conversation->getOriginal('assignee_id'), 'team_id' => $conversation->getOriginal('team_id')];
            $conversation->save();
            if ($assigned) {
                // the assignment timeline (Team), in the same transaction
                $this->events->dispatch(new ConversationAssigned(
                    $conversation->workspace_id, $conversation->id, $conversation->assignee_id, is_string($before['assignee_id']) ? $before['assignee_id'] : null,
                    $conversation->team_id, is_string($before['team_id']) ? $before['team_id'] : null, $source, $actorId, $reason,
                ));
            }
            if ($statusChanged) {
                // webhooks (#285): a person (or the public API) closed or reopened it; a customer reopening is CustomersWrote
                $closed = $conversation->status === ConversationStatus::Closed;
                $event = new IntegrationEvent($conversation->workspace_id, $closed ? 'conversation.closed' : 'conversation.opened', ['conversation' => [
                    'id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'number_id' => $conversation->number_id,
                    'status' => $conversation->status->value, 'assignee_id' => $conversation->assignee_id, 'team_id' => $conversation->team_id,
                ], ...($closed ? [] : ['opened' => 'reopened']), 'by' => $source === 'api' ? 'api' : ($actorId === null ? 'system' : 'person')]);
                DB::afterCommit(fn () => app(EventPublisher::class)->publish($event));
            }
        });

        return $this->notify($conversation);
    }

    /** A change outside the row (its tags): the row's updated_at moves, and the team is told. */
    private function touched(Conversation $conversation): Conversation
    {
        $conversation->touch();

        return $this->notify($conversation);
    }

    private function notify(Conversation $conversation): Conversation
    {
        $payload = [self::event($conversation)];
        DB::afterCommit(function () use ($payload): void {
            $this->realtime->publish($payload);
            $this->badges->push();
        });

        return $conversation;
    }
}
