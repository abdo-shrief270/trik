<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Tag;

/**
 * What an automation's steps do to a customer's conversation (WP21), by contact id: tag, assign, move to a team, write a
 * note. Each answers a stable outcome code instead of throwing, so a step records why it did nothing. The same rules as a
 * person's action: the assignee must see conversations, the team must exist, a tag must be the workspace's. Changes go
 * through ManageConversation (real time, the assignment timeline with `source auto`, reason `automation`).
 */
final class ConversationActions
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ManageConversation $manage,
        private readonly InboxNotes $notes,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly TeamDirectory $teams,
    ) {}

    public function conversationId(string $contactId): ?string
    {
        return $this->conversation($contactId)?->id;
    }

    /** @return list<string> the tags on the customer's conversation */
    public function tagIds(string $contactId): array
    {
        $conversation = $this->conversation($contactId);
        if ($conversation === null) {
            return [];
        }

        return array_values(DB::table('inbox_conversation_tags')->where('conversation_id', $conversation->id)
            ->pluck('tag_id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /** @return 'done'|'unchanged'|'no-conversation'|'unknown-tag'|'too-many-tags' */
    public function tag(string $contactId, string $tagId, bool $add): string
    {
        $conversation = $this->conversation($contactId);
        if ($conversation === null) {
            return 'no-conversation';
        }
        if (! Tag::query()->whereKey($tagId)->exists()) {
            return 'unknown-tag';
        }
        try {
            $changed = $add ? $this->manage->addTags($conversation, [$tagId], 'automation') : $this->manage->removeTags($conversation, [$tagId]);
        } catch (Problem $e) {
            return $e->problemCode === 'too-many-tags' ? 'too-many-tags' : throw $e;
        }

        return $changed ? 'done' : 'unchanged';
    }

    /** @return 'done'|'unchanged'|'no-conversation'|'assignee-cannot-view'|'unknown-team' */
    public function assign(string $contactId, ?string $userId, ?string $teamId): string
    {
        $conversation = $this->conversation($contactId);
        if ($conversation === null) {
            return 'no-conversation';
        }
        if ($userId !== null) {
            $access = $this->permissions->access($this->tenant->require(), $userId);
            if ($access === null || ! $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                return 'assignee-cannot-view';
            }
        }
        if ($teamId !== null && ! $this->teams->exists($teamId)) {
            return 'unknown-team';
        }
        $changes = [];
        if ($teamId !== null) {
            $changes['team_id'] = $teamId;
        }
        if ($userId !== null) {
            $changes['assignee_id'] = $userId;
            $changes['assignment_source'] = 'auto';
        }
        $before = [$conversation->assignee_id, $conversation->team_id];
        $this->manage->save($conversation, $changes, null, 'auto', 'automation');

        return [$conversation->assignee_id, $conversation->team_id] === $before ? 'unchanged' : 'done';
    }

    /** An internal note on the customer's conversation, written in the name of the automation's publisher. */
    public function note(string $contactId, string $authorId, string $text): ?string
    {
        $conversation = $this->conversation($contactId);

        return $conversation === null ? null : $this->notes->create($conversation, $authorId, mb_substr($text, 0, 2000), [])->id;
    }

    /** An internal note by the AI agent (not a person) on the contact's latest conversation. */
    public function agentNote(string $contactId, string $text): ?string
    {
        $conversation = $this->conversation($contactId);

        return $conversation === null ? null : $this->notes->createAsAgent($conversation, mb_substr($text, 0, 2000))->id;
    }

    private function conversation(string $contactId): ?Conversation
    {
        return Conversation::query()->where('contact_id', $contactId)->orderByDesc('last_message_at')->first();
    }
}
