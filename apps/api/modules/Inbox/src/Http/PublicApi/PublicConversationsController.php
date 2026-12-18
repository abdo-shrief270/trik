<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ManageConversation;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\WhatsApp\Application\MessageHistory;

/**
 * Conversations through the public API (#284): list and read (`conversations:read`), their messages
 * (`messages:read`), assign and close (`conversations:write`). A key assigns like a member holding
 * `inbox.conversations.assign` would, to a teammate who can see conversations; its changes are recorded with source
 * `api`. Phones are masked without `contacts.pii`.
 */
final class PublicConversationsController
{
    public function index(Request $request): JsonResponse
    {
        $in = PublicInput::query($request, [
            'status' => ['sometimes', 'in:open,closed'], 'contact_id' => ['sometimes', 'uuid'], 'assignee_id' => ['sometimes', 'uuid'],
            'updated_since' => PublicInput::sinceRule(),
        ]);
        $since = PublicInput::since($in['updated_since'] ?? null);
        // the public API covers WhatsApp conversations (WP26's channels are not in its contract yet)
        $page = Conversation::query()->where('channel', 'whatsapp')
            ->when(isset($in['status']), fn ($q) => $q->where('status', $in['status']))
            ->when(isset($in['contact_id']), fn ($q) => $q->where('contact_id', $in['contact_id']))
            ->when(isset($in['assignee_id']), fn ($q) => $q->where('assignee_id', $in['assignee_id']))
            ->when($since !== null, fn ($q) => $q->where('last_message_at', '>=', $since))
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['last_message_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Conversation $c): array => self::present($c));
    }

    public function show(string $conversation): JsonResponse
    {
        return response()->json(['data' => self::present(self::find($conversation))]);
    }

    /** Newest first, cursor-paginated (`messages:read`). */
    public function messages(Request $request, string $conversation, ContactDirectory $contacts, MessageHistory $history): JsonResponse
    {
        PublicInput::query($request, []);
        $model = self::find($conversation);
        $contactId = $model->contact_id ?? throw Problem::notFound();
        $phone = $contacts->find([$contactId])[$contactId]['phone'] ?? throw Problem::notFound();
        $page = $history->forContact((string) $phone, CursorPage::perPage($request), CursorPage::cursor($request, MessageHistory::CURSOR));

        return CursorPage::response($page, fn (array $m): array => $m);
    }

    public function assign(Request $request, string $conversation, ManageConversation $manage): JsonResponse
    {
        $model = self::find($conversation);
        $data = PublicInput::validate($request->all(), ['assignee_id' => ['present', 'nullable', 'uuid']], ['assignee_id']);
        if (PublicInput::caller($request)->sandbox) {
            return response()->json(['data' => self::present($model)]);
        }

        return response()->json(['data' => self::present($manage->assignForApi($model, isset($data['assignee_id']) ? (string) $data['assignee_id'] : null))]);
    }

    public function close(Request $request, string $conversation, ManageConversation $manage): JsonResponse
    {
        $model = self::find($conversation);
        PublicInput::validate($request->all(), [], []);
        if (PublicInput::caller($request)->sandbox || $model->status === ConversationStatus::Closed) {
            return response()->json(['data' => self::present($model)]);
        }

        return response()->json(['data' => self::present($manage->setStatus($model, ConversationStatus::Closed, 'api'))]);
    }

    /** @return array<string, mixed> */
    public static function present(Conversation $c): array
    {
        return [
            'id' => $c->id, 'contact_id' => $c->contact_id, 'number_id' => $c->number_id, 'status' => $c->status->value,
            'assignee_id' => $c->assignee_id, 'team_id' => $c->team_id, 'priority' => $c->priority->value, 'unread_count' => $c->unread_count,
            'last_message_at' => $c->last_message_at->toIso8601String(), 'last_message_direction' => $c->last_message_direction,
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(), 'window_open' => $c->last_inbound_at !== null && $c->last_inbound_at->gt(now()->subDay()),
            'snoozed_until' => $c->snoozed_until?->toIso8601String(), 'closed_at' => $c->closed_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    private static function find(string $id): Conversation
    {
        return Conversation::query()->where('channel', 'whatsapp')->whereKey($id)->first() ?? throw Problem::notFound();
    }
}
