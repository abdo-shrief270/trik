<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\Events\MentionsCreated;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Mention;
use Modules\Inbox\Infrastructure\Models\Note;
use Modules\Workspaces\Application\AuditLog;

/**
 * Internal notes and @mentions (#62). A note is the team's only: it never reaches WhatsApp. Each mentioned team member
 * gets a mention (their feed and unread count) and `mention.created` on their own channel; the team gets `note.*` on the
 * inbox channel. Editing a note is its author's alone; deleting is too, except for owners and admins (`inbox.notes.delete_any`), who
 * can delete anyone's. Both go to the workspace audit log (a deletion with the note's author).
 */
final class InboxNotes
{
    public const int MAX_MENTIONS = 10;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly Realtime $realtime,
        private readonly AuditLog $audit,
        private readonly ContactDirectory $contacts,
        private readonly UserLookup $users,
    ) {}

    /** @param list<string> $mentions */
    public function create(Conversation $conversation, string $authorId, string $body, array $mentions): Note
    {
        $mentions = $this->validMentions($mentions, $authorId);

        return DB::transaction(function () use ($conversation, $authorId, $body, $mentions): Note {
            $note = new Note;
            $note->fill(['conversation_id' => $conversation->id, 'author_id' => $authorId, 'body' => $body]);
            $note->mentions = $mentions;
            $note->save();
            $created = $this->mention($note, $mentions);
            $this->publish([$this->noteEvent('note.created', $note), ...$created]);

            return $note;
        });
    }

    /**
     * A note by the AI agent (its hand-off summary, #262): written as the agent (Note::AI_AGENT_AUTHOR), not as a person,
     * so it never borrows the name of whoever last saved the agent's settings (who may have left the workspace).
     */
    public function createAsAgent(Conversation $conversation, string $body): Note
    {
        return DB::transaction(function () use ($conversation, $body): Note {
            $note = new Note;
            $note->fill(['conversation_id' => $conversation->id, 'author_id' => Note::AI_AGENT_AUTHOR, 'body' => $body]);
            $note->mentions = [];
            $note->save();
            $this->publish([$this->noteEvent('note.created', $note)]);

            return $note;
        });
    }

    /** @param list<string>|null $mentions null keeps them */
    public function update(Note $note, string $actorId, ?string $body, ?array $mentions): Note
    {
        $this->ensureAuthor($note, $actorId);
        $mentions = $mentions === null ? $note->mentions : $this->validMentions($mentions, $actorId);

        $before = $note->mentions;
        if ($body !== null) {
            $note->body = $body;
        }
        $note->mentions = $mentions;
        if (! $note->isDirty()) {
            return $note;
        }

        DB::transaction(function () use ($note, $before, $mentions): void {
            $note->edited_at = now();
            $note->save();

            $removed = array_values(array_diff($before, $mentions));
            if ($removed !== []) {
                Mention::query()->where('note_id', $note->id)->whereIn('user_id', $removed)->delete();
            }
            $created = $this->mention($note, array_values(array_diff($mentions, $before)));
            $this->publish([$this->noteEvent('note.updated', $note), ...$created]);
        });
        // the audit log is on the catalog: written once the note is
        $this->audit->workspace($note->workspace_id, 'inbox.note_edited', $actorId, null, ['note_id' => $note->id, 'conversation_id' => $note->conversation_id]);

        return $note;
    }

    /** The author deletes their note; owners and admins (`inbox.notes.delete_any`, $deleteAny) delete anyone's. */
    public function delete(Note $note, string $actorId, bool $deleteAny = false): void
    {
        if (! $deleteAny) {
            $this->ensureAuthor($note, $actorId);
        }

        DB::transaction(function () use ($note): void {
            $note->delete(); // its mentions go with it (on delete cascade)
            $this->publish([$this->noteEvent('note.deleted', $note)]);
        });
        $this->audit->workspace($note->workspace_id, 'inbox.note_deleted', $actorId, null, ['note_id' => $note->id, 'conversation_id' => $note->conversation_id, 'author_id' => $note->author_id]);
    }

    private function ensureAuthor(Note $note, string $actorId): void
    {
        if ($note->author_id !== $actorId) {
            throw Problem::forbidden('not-note-author', 'Only the person who wrote a note can change it, and only they or an admin can delete it.');
        }
    }

    /**
     * Team members who can see conversations; the author mentioning themselves is dropped.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function validMentions(array $ids, string $authorId): array
    {
        $ids = array_values(array_filter(array_unique(array_map('strtolower', $ids)), fn (string $id): bool => $id !== $authorId));
        if (count($ids) > self::MAX_MENTIONS) {
            throw Problem::invalid(['mentions' => ['Mention up to '.self::MAX_MENTIONS.' people.']]);
        }
        $workspace = $this->tenant->require();
        foreach ($ids as $id) {
            $access = $this->permissions->access($workspace, $id);
            if ($access === null || ! $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                throw Problem::unprocessable('mention-not-member', 'You can only mention people on this workspace\'s team who can see conversations.', ['user_id' => $id]);
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<string>  $userIds
     * @return list<array{channel: string, data: array<string, mixed>}>
     */
    private function mention(Note $note, array $userIds): array
    {
        $events = [];
        if ($userIds === []) {
            return $events;
        }
        // names for the toast ("Sara mentioned you on Mona's conversation", #548): no request back for them
        $contactId = Conversation::query()->whereKey($note->conversation_id)->value('contact_id');
        $customer = is_string($contactId) ? ($this->contacts->find([$contactId])[$contactId]['name'] ?? null) : null;
        $author = $this->users->find([$note->author_id])[$note->author_id]['name'] ?? null;
        event(new MentionsCreated($note->workspace_id, $note->conversation_id, $note->id, $note->author_id, $userIds));
        foreach ($userIds as $userId) {
            $mention = Mention::query()->create([
                'note_id' => $note->id,
                'conversation_id' => $note->conversation_id,
                'user_id' => $userId,
                'author_id' => $note->author_id,
                'created_at' => now(),
            ]);
            $events[] = ['channel' => Channels::user($userId), 'data' => [
                'type' => 'mention.created',
                'workspace_id' => $note->workspace_id,
                'id' => $mention->id,
                'note_id' => $note->id,
                'conversation_id' => $note->conversation_id,
                'author_id' => $note->author_id,
                'author_name' => $author,
                'customer_name' => $customer,
            ]];
        }

        return $events;
    }

    /** @return array{channel: string, data: array<string, mixed>} */
    private function noteEvent(string $type, Note $note): array
    {
        return ['channel' => Channels::inbox($note->workspace_id), 'data' => [
            'type' => $type,
            'id' => $note->id,
            'conversation_id' => $note->conversation_id,
            'author_id' => $note->author_id,
            'author_kind' => $note->authorKind(),
        ]];
    }

    /** @param list<array{channel: string, data: array<string, mixed>}> $events */
    private function publish(array $events): void
    {
        DB::afterCommit(fn () => $this->realtime->publish($events));
    }
}
