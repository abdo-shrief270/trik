<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\Events\ConversationTagged;
use Modules\Inbox\Infrastructure\Models\Tag;

/**
 * Tags on conversations (#68): read for many conversations in one query, replace, add and remove. Tags added are
 * announced after commit (`ConversationTagged`, Automations' "contact tagged" trigger).
 */
final class ConversationTags
{
    public const int MAX_PER_CONVERSATION = 10;

    /**
     * @param  list<string>  $conversationIds
     * @return array<string, list<array{id: string, name: string, color: string}>> conversation id => tags, by name
     */
    public function forConversations(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('inbox_conversation_tags as ct')->join('inbox_tags as t', 't.id', '=', 'ct.tag_id')
            ->whereIn('ct.conversation_id', $conversationIds)->orderBy('t.name')
            ->get(['ct.conversation_id', 't.id', 't.name', 't.color']) as $row) {
            $out[(string) $row->conversation_id][] = ['id' => (string) $row->id, 'name' => (string) $row->name, 'color' => (string) $row->color];
        }

        return $out;
    }

    /**
     * Every id must be a tag of the active workspace (RLS hides the others, so another workspace's tag is unknown).
     *
     * @param  list<string>  $tagIds
     * @return list<string>
     */
    public function known(array $tagIds): array
    {
        $tagIds = array_values(array_unique($tagIds));
        $found = $tagIds === [] ? [] : Tag::query()->whereIn('id', $tagIds)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();

        if (count($found) !== count($tagIds)) {
            throw Problem::unprocessable('unknown-tag', 'One of those tags is not in this workspace\'s tag list.');
        }

        return $tagIds;
    }

    /**
     * @param  list<string>  $tagIds  known tags
     * @return bool whether anything changed
     */
    public function replace(string $conversationId, array $tagIds): bool
    {
        if (count($tagIds) > self::MAX_PER_CONVERSATION) {
            throw Problem::unprocessable('too-many-tags', 'A conversation can have up to '.self::MAX_PER_CONVERSATION.' tags.');
        }
        $current = $this->ids($conversationId);
        $add = array_values(array_diff($tagIds, $current));
        $remove = array_values(array_diff($current, $tagIds));

        if ($remove !== []) {
            DB::table('inbox_conversation_tags')->where('conversation_id', $conversationId)->whereIn('tag_id', $remove)->delete();
        }
        $this->insert($conversationId, $add);

        return $add !== [] || $remove !== [];
    }

    /**
     * @param  list<string>  $tagIds  known tags
     * @param  string|null  $origin  `automation` when an automation's step adds them (no automation starts from that)
     */
    public function add(string $conversationId, array $tagIds, ?string $origin = null): bool
    {
        $current = $this->ids($conversationId);
        $add = array_values(array_diff($tagIds, $current));
        if (count($current) + count($add) > self::MAX_PER_CONVERSATION) {
            throw Problem::unprocessable('too-many-tags', 'A conversation can have up to '.self::MAX_PER_CONVERSATION.' tags.');
        }
        $this->insert($conversationId, $add, $origin);

        return $add !== [];
    }

    /** @param list<string> $tagIds */
    public function remove(string $conversationId, array $tagIds): bool
    {
        return DB::table('inbox_conversation_tags')->where('conversation_id', $conversationId)->whereIn('tag_id', $tagIds)->delete() > 0;
    }

    /** @return list<string> */
    private function ids(string $conversationId): array
    {
        return array_values(DB::table('inbox_conversation_tags')->where('conversation_id', $conversationId)->pluck('tag_id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /** @param list<string> $tagIds */
    private function insert(string $conversationId, array $tagIds, ?string $origin = null): void
    {
        if ($tagIds === []) {
            return;
        }
        $workspace = app(TenantContext::class)->require();
        DB::table('inbox_conversation_tags')->insertOrIgnore(array_map(fn (string $tag): array => [
            'conversation_id' => $conversationId, 'tag_id' => $tag, 'workspace_id' => $workspace, 'created_at' => now(),
        ], $tagIds));
        DB::afterCommit(fn () => event(new ConversationTagged($workspace, $conversationId, $tagIds, $origin)));
    }
}
