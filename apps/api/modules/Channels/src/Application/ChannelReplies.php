<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Queue\StoredJobs;
use App\Support\Realtime\Realtime;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Channels\Application\Jobs\SendChannelMessage;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\ChannelWindow;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Inbox\Application\ChannelActivity;
use Modules\Inbox\Application\RecordChannelActivity;

/**
 * A person's reply in the inbox to a Messenger, Instagram or website chat conversation (WP26). Text only for now.
 *
 *  - Messenger and Instagram: free-form within 24 hours of the customer's last message; after that, with the human
 *    agent tag (`tag: human_agent`, only when Trik's Meta app has it: META_HUMAN_AGENT_TAG) up to 7 days; otherwise
 *    `409 window-closed`. Logged as queued and sent on the queue (SendChannelMessage).
 *  - The website chat: stored as sent and pushed to the visitor's real-time channel (they read it when they come back
 *    otherwise).
 *  - The collision guard (#63) works as on WhatsApp: `last_seen_message_id`, `force`.
 */
final class ChannelReplies
{
    public function __construct(private readonly RecordChannelActivity $inbox, private readonly Realtime $realtime, private readonly StoredJobs $jobs) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['text'])],
            'text' => ['required', 'string', 'max:2000'],
            'tag' => ['sometimes', 'nullable', Rule::in(['human_agent'])],
            'last_seen_message_id' => ['sometimes', 'nullable', 'uuid'],
            'force' => ['sometimes', 'boolean'],
        ];
    }

    public static function windowFor(Channel $channel, ?DateTimeImmutable $lastInboundAt): ChannelWindow
    {
        return ChannelWindow::at($channel, now()->toDateTimeImmutable(), $lastInboundAt, (bool) config('channels.meta.human_agent', false));
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     * @return array<string, mixed> the message
     */
    public function send(string $conversationId, string $identityId, array $data, ?string $userId, callable $lockConversation): array
    {
        $identity = Identity::query()->find($identityId) ?? throw Problem::notFound();
        $account = ChannelAccounts::sendable($identity->account_id);
        $text = trim((string) $data['text']);
        if ($text === '') {
            throw Problem::invalid(['text' => ['Write something to send.']]);
        }
        if ($account->kind === Channel::Instagram && mb_strlen($text) > 1000) {
            throw Problem::invalid(['text' => ['Instagram messages are at most 1000 characters.']]);
        }

        $tag = null;
        if ($account->kind->isMeta()) {
            $window = self::windowFor($account->kind, $identity->last_inbound_at?->toDateTimeImmutable());
            $mode = $window->replyMode();
            if ($mode === null || ($mode === 'human_agent' && ($data['tag'] ?? null) !== 'human_agent')) {
                throw Problem::make(409, 'window-closed', $mode === 'human_agent'
                    ? 'The customer last wrote more than 24 hours ago. A person may still answer with the human agent tag (tag: human_agent).'
                    : 'The customer last wrote too long ago. Meta allows no message until they write again.', ['window' => $window->toArray()]);
            }
            $tag = $mode === 'human_agent' ? 'human_agent' : null;
        }

        $message = DB::transaction(function () use ($conversationId, $identity, $account, $text, $tag, $userId, $data, $lockConversation): ChannelMessage {
            $lockConversation($conversationId);
            $this->guard($identity->id, $data, $userId);
            $webchat = $account->kind === Channel::Webchat;
            $message = ChannelMessage::query()->create([
                'account_id' => $account->id,
                'identity_id' => $identity->id,
                'channel' => $account->kind,
                'direction' => 'out',
                'type' => 'text',
                'body' => ['text' => $text],
                'status' => $webchat ? 'sent' : 'queued',
                'tag' => $tag,
                'sent_by' => $userId,
                'sent_at' => $webchat ? now() : null,
                'created_at' => now(),
            ]);
            $this->inbox->record($account->workspace_id, [new ChannelActivity($identity->id, $account->kind->value, 'out', $message->created_at->toDateTimeImmutable(), 'text', $text, false, $userId)]);

            if ($webchat) {
                $payload = Webchat::visitorMessage($message, $userId === null ? null : (app(UserLookup::class)->find([$userId])[$userId]['name'] ?? null));
                $channel = Webchat::channel($identity->external_id);
                DB::afterCommit(fn () => $this->realtime->publish([['channel' => $channel, 'data' => ['type' => 'message.created', 'message' => $payload]]]));
            } else {
                $this->jobs->dispatch(new SendChannelMessage($message->id, $account->workspace_id, $identity->id));
            }

            return $message;
        });

        return $message->refresh()->toApi();
    }

    /**
     * The collision guard (#63): a newer outbound message by someone else after the one the agent last saw.
     *
     * @param  array<string, mixed>  $data
     */
    private function guard(string $identityId, array $data, ?string $userId): void
    {
        $seen = $data['last_seen_message_id'] ?? null;
        if (! is_string($seen) || in_array($data['force'] ?? false, [true, 1, '1', 'true'], true)) {
            return;
        }
        $at = ChannelMessage::query()->where('identity_id', $identityId)->whereKey($seen)->value('created_at');
        if ($at === null) {
            throw Problem::invalid(['last_seen_message_id' => ['Not a message of this conversation.']]);
        }
        // (created_at, id): a reply in the same second as the seen message is newer when its id (UUIDv7) is
        $newer = ChannelMessage::query()->where('identity_id', $identityId)->where('direction', 'out')
            ->whereRaw('(created_at, id) > (?::timestamptz, ?::uuid)', [$at, $seen])
            ->where(fn ($q) => $q->whereNull('sent_by')->when($userId !== null, fn ($q) => $q->orWhere('sent_by', '<>', $userId)))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($newer !== null) {
            throw Problem::make(409, 'conversation-changed', 'Someone else replied to this customer after the last message you saw. Read it, then send again (or send anyway).', ['message' => $newer->toApi()]);
        }
    }

    /** Sends a queued Messenger or Instagram message (the job). */
    public static function deliver(ChannelMessage $message, Account $account, MetaClients $clients): void
    {
        $identity = Identity::query()->findOrFail($message->identity_id);
        $token = ChannelAccounts::token($account) ?? throw new Exceptions\MetaRequestFailed('The token can no longer be read.', 'token-invalid');
        $mid = $clients->for($account->workspace_id)->send($account->kind->value, (string) ($account->page_id ?? $account->external_id), $token,
            $identity->external_id, (string) ($message->body['text'] ?? ''), $message->tag);
        DB::transaction(function () use ($message, $mid): void {
            // Meta's echo of this very message can arrive before its answer: it was written as an outbound message of
            // its own (no row had the id yet). This row is the message: the echo's copy goes.
            ChannelMessage::query()->where('account_id', $message->account_id)->where('provider_message_id', $mid)->whereKeyNot($message->id)->delete();
            $message->update(['status' => 'sent', 'provider_message_id' => $mid, 'sent_at' => now(), 'error' => null]);
        });
    }
}
