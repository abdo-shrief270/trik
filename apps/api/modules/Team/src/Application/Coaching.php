<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Application\ConversationReader;
use Modules\Workspaces\Application\AuditLog;
use stdClass;

/**
 * Coaching notes (#277): private notes from supervisors to an agent, optionally about a conversation. The agent reads
 * their own (and is told in real time, `coaching_note.created` on `user:{agent}`); supervisors read everyone's; the
 * author deletes theirs. Never shown in the conversation itself.
 */
final class Coaching
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TeamPeople $people,
        private readonly ConversationReader $conversations,
        private readonly AuditLog $audit,
        private readonly Realtime $realtime,
    ) {}

    /** @return list<array<string, mixed>> newest first, `before` a note id */
    public function notes(string $agentId, ?string $before, int $limit): array
    {
        $rows = DB::table('team_coaching_notes')->where('workspace_id', $this->tenant->require())->where('agent_id', $agentId)
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit)->get();

        return array_values(array_map(fn (stdClass $r): array => self::present($r), $rows->all()));
    }

    /** @return array<string, mixed> */
    public function add(string $agentId, string $body, ?string $conversationId, string $authorId): array
    {
        $this->people->assertAgent($agentId, 'agent_id');
        if ($conversationId !== null && $this->conversations->contactOf($conversationId) === null) {
            throw Problem::invalid(['conversation_id' => ['Not a conversation of this workspace.']]);
        }
        $ws = $this->tenant->require();
        $id = (string) Str::uuid7();
        $row = ['id' => $id, 'workspace_id' => $ws, 'agent_id' => $agentId, 'author_id' => $authorId, 'conversation_id' => $conversationId, 'body' => trim($body), 'created_at' => now()];
        DB::transaction(function () use ($row, $ws, $authorId, $agentId, $id): void {
            DB::table('team_coaching_notes')->insert($row);
            DB::afterCommit(function () use ($ws, $authorId, $agentId, $id): void {
                $this->audit->workspace($ws, 'team.coaching_note_created', $authorId, $agentId, ['note_id' => $id]);
                $this->realtime->publish([['channel' => Channels::user($agentId), 'data' => ['type' => 'coaching_note.created', 'workspace_id' => $ws, 'note_id' => $id]]]);
            });
        });

        return self::present((object) $row);
    }

    public function delete(string $noteId, string $actorId): void
    {
        $ws = $this->tenant->require();
        $note = Str::isUuid($noteId) ? DB::table('team_coaching_notes')->where('workspace_id', $ws)->where('id', $noteId)->first() : null;
        if ($note === null) {
            throw Problem::notFound('note-not-found', 'No such coaching note in this workspace.');
        }
        if ((string) $note->author_id !== $actorId) {
            throw Problem::forbidden('not-note-author', 'Only the author deletes a coaching note.');
        }
        DB::table('team_coaching_notes')->where('id', $noteId)->delete();
        $this->audit->workspace($ws, 'team.coaching_note_deleted', $actorId, (string) $note->agent_id, ['note_id' => $noteId]);
    }

    /** @return array<string, mixed> */
    private static function present(stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'agent_id' => (string) $r->agent_id,
            'author_id' => (string) $r->author_id,
            'conversation_id' => $r->conversation_id === null ? null : (string) $r->conversation_id,
            'body' => (string) $r->body,
            'created_at' => Carbon::parse($r->created_at)->utc()->toIso8601String(),
        ];
    }
}
