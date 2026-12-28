<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationFilters;
use Modules\Inbox\Application\ConversationPresenter;
use Modules\Inbox\Application\ConversationSearch;
use Modules\Inbox\Application\ConversationTags;
use Modules\Inbox\Application\InboxLimits;
use Modules\Inbox\Application\ManageConversation;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Domain\Priority;
use Modules\Inbox\Domain\SearchSnippet;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\WhatsApp\Application\MessageHistory;

final class ConversationController
{
    /**
     * The inbox list, newest activity first. Filters (ConversationFilters): status=open|closed|all (default open),
     * assignee=me|unassigned|{user id}, unread=1, tag, priority, snoozed=exclude|only|include, mentioned=1, q,
     * team={team id}|none (#84), overdue=1 (#231), order=any|none|{group} (W1). `sort=oldest_waiting` lists only the
     * conversations a customer waits in, the longest wait first. assignee, tag, priority, team, number, channel and order
     * take several values, comma-separated.
     */
    public function index(Request $request, ConversationPresenter $presenter, ConversationFilters $filters, InboxLimits $limits, TenantContext $tenant, ContactDirectory $contacts, MessageHistory $messages): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(self::listRules());
        $userId = self::userId($request);

        if (isset($data['q']) && trim((string) $data['q']) !== '') {
            $limits->hit('search', $tenant->require(), $userId, InboxLimits::SEARCHES_PER_MINUTE);
        }

        $query = $filters->apply(Conversation::query(), $data, $userId);
        [$column, $direction] = ($data['sort'] ?? 'newest') === 'oldest_waiting' ? ['awaiting_since', 'asc'] : ['last_message_at', 'desc'];
        $page = $query
            ->when($column === 'awaiting_since', fn ($q) => $q->whereNotNull('awaiting_since'))
            ->orderBy($column, $direction)
            ->orderBy('id', $direction)
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, [$column => 'datetime', 'id' => 'uuid']));

        /** @var list<Conversation> $items */
        $items = array_values($page->items());
        $shown = [];
        foreach ($presenter->many($items) as $i => $row) {
            $shown[$items[$i]->id] = $row;
        }
        $q = isset($data['q']) ? trim((string) $data['q']) : '';
        if ($q !== '') {
            $shown = $this->withMatches($shown, $items, $q, $contacts, $messages);
        }

        return CursorPage::response($page, fn (Conversation $c): array => $shown[$c->id]);
    }

    /**
     * A search's results say why each one matched (#548): `match.in` is `message` with the newest matching message and
     * a plain-text snippet around the match (before, text, after), or `contact` (the name or the phone matched).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<Conversation>  $items
     * @return array<string, array<string, mixed>>
     */
    private function withMatches(array $rows, array $items, string $q, ContactDirectory $contacts, MessageHistory $messages): array
    {
        $people = $contacts->find(array_values(array_unique(array_filter(array_map(fn (Conversation $c): ?string => $c->contact_id, $items)))));
        $phones = array_values(array_unique(array_map(fn (array $p): string => $p['phone'], $people)));
        $found = $messages->latestMatches($q, $phones, ConversationSearch::MESSAGE_DAYS);
        foreach ($items as $c) {
            $hit = $c->contact_id === null ? null : ($found[$people[$c->contact_id]['phone'] ?? ''] ?? null);
            $rows[$c->id]['match'] = $hit === null ? ['in' => 'contact'] : [
                'in' => 'message',
                'message_id' => $hit['message_id'],
                'at' => $hit['at'],
                'snippet' => SearchSnippet::around($hit['text'], $q) ?? ['before' => mb_substr($hit['text'], 0, 120), 'text' => '', 'after' => ''],
            ];
        }

        return $rows;
    }

    public function show(string $conversation, ConversationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(Conversation::query()->findOrFail($conversation))]);
    }

    /** Close or reopen, assign or unassign, move to a team, priority and tags. */
    public function update(Request $request, string $conversation, ManageConversation $manage, ConversationPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(ConversationStatus::class)],
            'assignee_id' => ['sometimes', 'nullable', 'uuid'],
            'expected_user_id' => ['sometimes', 'nullable', 'uuid'], // who the caller saw it with, null for nobody
            'team_id' => ['sometimes', 'nullable', 'uuid'],
            'priority' => ['sometimes', Rule::enum(Priority::class)],
            'tag_ids' => ['sometimes', 'array', 'max:'.ConversationTags::MAX_PER_CONVERSATION],
            'tag_ids.*' => ['uuid', 'distinct'],
        ]);

        $model = DB::transaction(function () use ($data, $conversation, $manage, $request): Conversation {
            $model = Conversation::query()->lockForUpdate()->findOrFail($conversation);

            if (array_key_exists('assignee_id', $data) && array_key_exists('expected_user_id', $data)) {
                ManageConversation::assertAssignee($model, $data['expected_user_id']);
            }
            if (array_key_exists('team_id', $data)) {
                $model = $manage->setTeam($model, $data['team_id'], self::userId($request), Gate::allows('inbox.conversations.assign'));
            }
            if (array_key_exists('assignee_id', $data)) {
                $model = $manage->assign($model, $data['assignee_id'], self::userId($request), Gate::allows('inbox.conversations.assign'));
            }
            if (isset($data['status'])) {
                $model = $manage->setStatus($model, ConversationStatus::from($data['status']));
            }
            if (isset($data['priority'])) {
                $model = $manage->setPriority($model, Priority::from($data['priority']));
            }
            if (array_key_exists('tag_ids', $data)) {
                /** @var list<string> $tags */
                $tags = array_values($data['tag_ids'] ?? []);
                $model = $manage->setTags($model, $tags);
            }

            return $model;
        });

        return response()->json(['data' => $presenter->one($model)]);
    }

    public function read(string $conversation, ManageConversation $manage, ConversationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($manage->markRead(Conversation::query()->findOrFail($conversation)))]);
    }

    /** @return array<string, mixed> the list's query, which the side panel's numbers take too */
    public static function listRules(): array
    {
        return [...ConversationFilters::rules(), 'sort' => ['sometimes', Rule::in(ConversationFilters::SORTS)]];
    }

    public static function userId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : throw Problem::make(401, 'unauthenticated');
    }
}
