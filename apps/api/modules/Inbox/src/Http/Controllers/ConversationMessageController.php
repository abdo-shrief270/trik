<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Channels\Application\ChannelMessages;
use Modules\Channels\Application\ChannelReplies;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationTimeline;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Note;
use Modules\WhatsApp\Application\MessageComposer;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Application\MessagePresenter;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\TemplateSendLimit;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;

final class ConversationMessageController
{
    /**
     * The customer's messages across the workspace's numbers, newest first, with the internal notes (#62) of the
     * page's time span: newer than the page's oldest message (unless it is the last page) and not newer than where
     * the page starts (the cursor), so each note shows on exactly one page. Order events and payment requests (W1) the same.
     */
    public function index(Request $request, string $conversation, ContactDirectory $contacts, MessageHistory $history, ChannelMessages $channelMessages, ConversationTimeline $timeline): JsonResponse
    {
        $model = Conversation::query()->findOrFail($conversation);
        $cursor = CursorPage::cursor($request, MessageHistory::CURSOR);
        // Messenger, Instagram and the website chat (WP26) keep their messages in the Channels module; WhatsApp: every
        // number the customer wrote from, a merged customer's too (#236)
        $page = $model->identity_id !== null
            ? $channelMessages->forIdentity($model->identity_id, CursorPage::perPage($request), $cursor)
            : $history->forContact($contacts->phonesOf($model->contact_id ?? throw Problem::notFound()) ?: throw Problem::notFound(), CursorPage::perPage($request), $cursor);

        $response = CursorPage::response($page, fn (array $m): array => $m);
        $items = $page->items();
        $last = $items === [] ? null : end($items);
        $from = $page->hasMorePages() && is_array($last) ? ($last['created_at'] ?? null) : null;
        $to = $cursor !== null && $cursor->pointsToNextItems() ? $cursor->parameter('created_at') : null;
        $fromPrevious = $cursor !== null && $cursor->pointsToPreviousItems();
        $notes = $fromPrevious ? collect() : Note::query()->where('conversation_id', $model->id)
            ->when(is_string($from), fn ($q) => $q->where('created_at', '>', $from))
            ->when(is_string($to), fn ($q) => $q->where('created_at', '<=', $to))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();

        /** @var array<string, mixed> $body */
        $body = $response->getData(true);
        $body['notes'] = $notes->map(fn (Note $n): array => $n->toApi())->values()->all();
        // what happened to the customer's orders and payments in the same time span (W1), for people who see orders
        $body = [...$body, ...$timeline->page($model, is_string($from) ? $from : null, is_string($to) ? $to : null, $fromPrevious)];

        return response()->json($body);
    }

    /**
     * Reply from the number the customer last wrote to. Free-form messages need the 24-hour window
     * to be open; after that only templates go out (WhatsApp would reject anything else).
     *
     * A template also needs `whatsapp.templates.view` (the picker lists them), counts against the workspace's
     * `template-sends` limit, and must be approved on the number in a category the inbox sends (marketing, utility).
     */
    public function store(
        Request $request,
        string $conversation,
        ContactDirectory $contacts,
        SendMessage $send,
        NumberTemplates $templates,
        TemplateSendLimit $limit,
        MessageHistory $history,
        MessageComposer $composer,
        ChannelReplies $channelReplies,
    ): JsonResponse {
        $model = Conversation::query()->findOrFail($conversation);
        if ($model->identity_id !== null) {
            // Messenger, Instagram and the website chat (WP26): text, their own window rules, the same collision guard
            $data = $request->validate(ChannelReplies::rules());
            $userId = is_string($id = $request->user()?->getAuthIdentifier()) ? $id : null;
            $lock = fn (string $id): mixed => Conversation::query()->whereKey($id)->lockForUpdate()->value('id');

            return response()->json(['data' => $channelReplies->send($model->id, $model->identity_id, $data, $userId, $lock)], 202);
        }
        $data = $request->validate([
            ...OutgoingMessages::rules(),
            'last_seen_message_id' => ['sometimes', 'nullable', 'uuid'],
            'force' => ['sometimes', 'boolean'],
        ]);
        if ($data['type'] === 'template') {
            Gate::authorize('whatsapp.templates.view');
        }

        if ($data['type'] !== 'template' && ! $model->window()->allowsFreeForm()) {
            throw Problem::conflict('window-closed', 'The customer last wrote more than 24 hours ago. Only a template can be sent until they write again.');
        }

        if ($model->number_id === null) {
            throw Problem::conflict('no-number', 'The number this customer wrote to is no longer connected. Send from a connected number instead.');
        }

        $id = $request->user()?->getAuthIdentifier();
        $userId = is_string($id) ? $id : null;
        $phones = $contacts->phonesOf($model->contact_id ?? throw Problem::notFound()) ?: throw Problem::notFound();
        // a merged customer (#236): reply to the number they last wrote from (its window is the open one)
        $phone = count($phones) > 1 ? ($history->lastInboundPhone($phones) ?? $phones[0]) : $phones[0];

        try {
            $to = PhoneNumber::fromString($phone);
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['message' => [$e->getMessage()]]);
        }
        // files, reactions, quoted replies and product cards need the conversation (#65, #66)
        [$message, $replyTo] = $composer->compose(array_diff_key($data, ['last_seen_message_id' => 0, 'force' => 0]), $model->number_id, $to->digits, $userId);

        if ($message instanceof TemplateMessage) {
            $limit->hit($request);
            $templates->ensureSendable($model->number_id, $message, NumberTemplates::INBOX_CATEGORIES);
        }

        $numberId = $model->number_id;
        $sendIt = fn () => $send->fromNumber($numberId, $to, $message, $replyTo, $userId);
        // the guard and the send under the conversation's row lock: two agents sending at once are serialized, so the
        // second one's guard sees the first one's reply (a check outside the lock would let both through)
        $row = self::guarded($data)
            ? DB::transaction(function () use ($model, $history, $phones, $data, $userId, $sendIt) {
                Conversation::query()->whereKey($model->id)->lockForUpdate()->value('id');
                $this->guard($history, $phones, $data, $userId);

                return $sendIt();
            })
            : $sendIt();

        return response()->json(['data' => app(MessagePresenter::class)->one($row->refresh())], 202);
    }

    /** @param array<string, mixed> $data */
    private static function guarded(array $data): bool
    {
        return is_string($data['last_seen_message_id'] ?? null) && ! in_array($data['force'] ?? false, [true, 1, '1', 'true'], true);
    }

    /**
     * The collision guard (#63): the agent says which message they last saw; if someone else (a teammate or an
     * automation) replied after it, the reply waits for them to look (409 `conversation-changed`, with that reply),
     * unless they send it anyway (`force`).
     *
     * @param  list<string>  $phones
     * @param  array<string, mixed>  $data
     */
    private function guard(MessageHistory $history, array $phones, array $data, ?string $userId): void
    {
        $seen = $data['last_seen_message_id'] ?? null;
        if (! is_string($seen) || ! self::guarded($data)) {
            return;
        }

        try {
            $newer = $history->newerReplyByOthers($phones, $seen, $userId);
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['last_seen_message_id' => [$e->getMessage()]]);
        }

        if ($newer !== null) {
            throw Problem::make(409, 'conversation-changed', 'Someone else replied to this customer after the last message you saw. Read it, then send again (or send anyway).', ['message' => $newer]);
        }
    }
}
